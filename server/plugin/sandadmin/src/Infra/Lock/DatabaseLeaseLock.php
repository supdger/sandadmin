<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * 数据库租约锁：host.cache.prewarm / host.cache.cleanup 一类严格写入的权威锁。
 * 授予事务在目标行加锁、验证登记及已释放或过期，从锁后数据库时间算截止并
 * 原子增加 fence_token，只有提交确认才返回许可。续租与释放匹配 owner/token/fence
 * 三件套；已知忙返回 null，错误或结果不明抛 LockUnavailable 并弃用会话，
 * 不接受不确定许可。fence_token 达 signed bigint 上限时冻结，不再授予。
 */
final class DatabaseLeaseLock
{
    public const DEFAULT_TTL_MS = 15000;
    public const MIN_TTL_MS = 5000;
    public const MAX_TTL_MS = 60000;

    private readonly LockDialect $dialect;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly LockRegistry $registry,
        private readonly string $ownerId,
        ?callable $monotonicClock = null,
    ) {
        if (strlen($ownerId) !== 32) {
            throw new \InvalidArgumentException('owner_id 必须恰 32 字符');
        }
        $this->dialect = LockDialect::fromConnection($conn);
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
    }

    /**
     * 领取租约；已被未过期持有人占用时返回 null（已知忙）。
     * 可选 beforeCommit 在同一授予事务内执行绑定写入；任一步失败整体回滚，
     * 避免先拿到租约、后绑定失败留下无申请单背书的活动执行权。
     * 接管场景必须同时传期望旧 owner/fence；行锁内不一致即失败，不得误抢新执行器。
     *
     * @param callable(DatabaseLease, Connection): void|null $beforeCommit
     * @throws LockUnavailable 错误或结果不明（grant_unknown/commit_unknown/frozen/unregistered）
     */
    public function acquire(
        LockResource $resource,
        int $ttlMs = self::DEFAULT_TTL_MS,
        ?callable $beforeCommit = null,
        ?string $expectedOwnerId = null,
        ?int $expectedFenceToken = null,
    ): ?DatabaseLease {
        $this->assertResource($resource);
        $this->assertTtl($ttlMs);
        if (($expectedOwnerId === null) !== ($expectedFenceToken === null)) {
            throw new \InvalidArgumentException('接管核验的 expectedOwnerId 与 expectedFenceToken 必须同时提供');
        }
        if ($expectedOwnerId !== null && $expectedOwnerId === '') {
            throw new \InvalidArgumentException('接管核验的 expectedOwnerId 不能为空');
        }
        if ($expectedFenceToken !== null && $expectedFenceToken <= 0) {
            throw new \InvalidArgumentException('接管核验的 expectedFenceToken 必须为正');
        }
        $this->assertStandaloneTransaction('授予');
        $token = random_bytes(32);
        $fence = 0;
        $expireAt = null;
        $generation = '';
        $lease = null;
        $this->conn->beginTransaction();
        try {
            $generation = $this->sessionGeneration();
            $now = $this->dbNow();
            $nowText = $this->formatTime($now);
            $this->conn->executeStatement(
                $this->dialect->lockInsertPlaceholderSql(),
                ['lock_key' => $resource->key(), 'now_time' => $nowText],
            );
            $row = $this->conn->executeQuery(
                $this->dialect->selectForUpdateSql(),
                ['lock_key' => $resource->key()],
            )->fetchAssociative();
            if (!is_array($row)) {
                throw new LockUnavailable('grant_unknown', '锁行占位后读取缺失：' . $resource->key());
            }
            $owner = $row['owner_id'];
            $expire = $this->parseTime($row['expire_time']);
            $fenceRaw = $row['fence_token'];
            if (!is_int($fenceRaw) && !(is_string($fenceRaw) && ctype_digit($fenceRaw))) {
                throw new LockUnavailable('grant_unknown', 'fence_token 读数非法：' . $resource->key());
            }
            $fence = (int) $fenceRaw;
            $unexpired = is_string($owner) && $owner !== '' && $expire !== null && $expire > $now;
            if ($expectedOwnerId !== null && is_string($owner) && $owner !== '') {
                // 接管比较必须在同一条行锁内完成：owner 或 fence 已变化说明他人抢先/原主复活，
                // 绝不能只凭“当前可拿”继续抢占。锁行已空时不比较旧 owner，允许原申请正常恢复。
                if ($owner !== $expectedOwnerId || $fence !== $expectedFenceToken) {
                    $this->conn->rollBack();
                    throw new LockUnavailable('takeover_conflict', '接管核验的 owner/fence 已变化，拒绝抢占执行租约');
                }
                if ($unexpired) {
                    $this->conn->rollBack();
                    throw new LockUnavailable('takeover_conflict', '接管核验时旧租约仍未过期，拒绝脑裂接管');
                }
            } elseif ($unexpired) {
                $this->conn->rollBack();

                return null;
            }
            if ($fence >= PHP_INT_MAX) {
                $this->conn->rollBack();
                throw new LockUnavailable('frozen', 'fence_token 已达 signed bigint 上限，锁冻结：' . $resource->key());
            }
            // 锁住行之后重采主库实时时间，从该时间算截止
            $now = $this->dbNow();
            $nowText = $this->formatTime($now);
            $expireAt = self::addMs($now, $ttlMs);
            $fence++;
            $this->conn->executeStatement(
                'UPDATE sand_system_lock SET owner_id = :owner_id, lease_token = :lease_token,'
                . ' expire_time = :expire_time, fence_token = :fence_token, update_time = :update_time'
                . ' WHERE lock_key = :lock_key',
                [
                    'owner_id' => $this->ownerId,
                    'lease_token' => $token,
                    'expire_time' => $this->formatTime($expireAt),
                    'fence_token' => $fence,
                    'update_time' => $nowText,
                    'lock_key' => $resource->key(),
                ],
                ['lease_token' => ParameterType::BINARY],
            );
            $lease = DatabaseLease::create($resource, $this->ownerId, $token, $fence, $ttlMs, ($this->clock)(), $generation);
            if ($beforeCommit !== null) {
                $binding = \Closure::fromCallable($beforeCommit);
                $binding->__invoke($lease, $this->conn);
            }
        } catch (LockUnavailable $unavailable) {
            $this->rollbackQuietly();
            throw $unavailable;
        } catch (\Throwable $error) {
            $this->rollbackQuietly();
            $this->discardSession();
            throw new LockUnavailable('grant_unknown', '锁授予失败：' . $error->getMessage(), $error);
        }
        try {
            $this->conn->commit();
        } catch (\Throwable $error) {
            // 提交结果不明：可能已授出也可能没有，弃用会话且不承认本次许可
            $this->discardSession();
            throw new LockUnavailable('commit_unknown', '锁授予提交结果不明', $error);
        }
        return $lease;
    }

    /**
     * 续租：匹配三件套且未过期才延长；过期后不可续期。
     *
     * @throws LockUnavailable expired/fence_mismatch/commit_unknown
     */
    public function renew(DatabaseLease $lease): DatabaseLease
    {
        $clock = ($this->clock)();
        if ($lease->expired($clock)) {
            throw new LockUnavailable('expired', '本地保守截止已过，不得续租：' . $lease->resource()->key());
        }
        $this->assertStandaloneTransaction('续租');
        $expireAt = null;
        $this->conn->beginTransaction();
        try {
            $row = $this->lockRow($lease->resource());
            $this->assertRowMatches($row, $lease);
            $now = $this->dbNow();
            $expire = $this->parseTime($row['expire_time']);
            if ($expire === null || $expire <= $now) {
                throw new LockUnavailable('expired', '租约已过期，不可续期：' . $lease->resource()->key());
            }
            $ttlMs = $lease->ttlMs();
            $expireAt = self::addMs($now, $ttlMs);
            $this->conn->executeStatement(
                'UPDATE sand_system_lock SET expire_time = :expire_time, update_time = :update_time'
                . ' WHERE lock_key = :lock_key',
                [
                    'expire_time' => $this->formatTime($expireAt),
                    'update_time' => $this->formatTime($now),
                    'lock_key' => $lease->resource()->key(),
                ],
            );
        } catch (LockUnavailable $unavailable) {
            $this->rollbackQuietly();
            throw $unavailable;
        } catch (\Throwable $error) {
            $this->rollbackQuietly();
            $this->discardSession();
            throw new LockUnavailable('grant_unknown', '锁续租失败：' . $error->getMessage(), $error);
        }
        try {
            $this->conn->commit();
        } catch (\Throwable $error) {
            $this->discardSession();
            throw new LockUnavailable('commit_unknown', '锁续租提交结果不明', $error);
        }
        return DatabaseLease::create(
            $lease->resource(),
            $lease->ownerId(),
            $lease->token(),
            $lease->fenceToken(),
            $lease->ttlMs(),
            ($this->clock)(),
            $lease->sessionGeneration(),
        );
    }

    /**
     * 释放：匹配三件套才清空 owner/token/expire，fence 保留不倒退；
     * 不匹配（已易主或已过期被重取）时静默放弃，绝不清他人的租约。
     */
    public function release(DatabaseLease $lease): void
    {
        $this->assertStandaloneTransaction('释放');
        $this->conn->beginTransaction();
        try {
            $row = $this->lockRow($lease->resource());
            if ($this->rowMatches($row, $lease)) {
                $this->conn->executeStatement(
                    'UPDATE sand_system_lock SET owner_id = NULL, lease_token = NULL, expire_time = NULL,'
                    . ' update_time = :update_time WHERE lock_key = :lock_key',
                    [
                        'update_time' => $this->formatTime($this->dbNow()),
                        'lock_key' => $lease->resource()->key(),
                    ],
                );
            }
        } catch (\Throwable $error) {
            $this->rollbackQuietly();
            $this->discardSession();
            throw new LockUnavailable('release_unknown', '锁释放失败：' . $error->getMessage(), $error);
        }
        try {
            $this->conn->commit();
        } catch (\Throwable $error) {
            $this->discardSession();
            throw new LockUnavailable('release_unknown', '锁释放提交结果不明', $error);
        }
    }

    /**
     * fencing 核验：在受保护写入自身的事务与同一物理主库内调用。
     * 对锁行 FOR UPDATE 把后继领取挡在本事务结束之后，校验 owner/token/fence
     * 与未到期；受保护 SQL 执行前与提交前各核验一次，任一不符即抛错放弃业务。
     * 本方法不开事务不提交，事务边界归调用方。
     *
     * @throws LockUnavailable fence_mismatch/expired
     */
    public function guard(DatabaseLease $lease, Connection $transaction): void
    {
        if ($transaction !== $this->conn) {
            throw new LockUnavailable('cross_backend', 'fencing 核验必须在授予租约的同一物理主库连接内');
        }
        if (!$transaction->isTransactionActive()) {
            throw new LockUnavailable('transaction_inactive', 'fencing 核验必须在受保护写入的活跃事务内');
        }
        try {
            $generation = $lease->sessionGeneration();
            if (!is_string($generation) || $generation === '' || !hash_equals($generation, $this->sessionGeneration())) {
                throw new LockUnavailable('session_mismatch', 'fencing 核验不认可其他物理主库会话代次授予的租约');
            }
            $row = $this->lockRow($lease->resource());
            $this->assertRowMatches($row, $lease);
            $now = $this->dbNow();
            $expire = $this->parseTime($row['expire_time']);
            if ($expire === null || $expire <= $now) {
                throw new LockUnavailable('expired', '租约已过期，受保护写入禁止继续：' . $lease->resource()->key());
            }
        } catch (LockUnavailable $unavailable) {
            throw $unavailable;
        } catch (\Throwable $error) {
            throw new LockUnavailable('grant_unknown', 'fencing 核验失败：' . $error->getMessage(), $error);
        }
    }

    /** @return array<string, mixed> */
    private function lockRow(LockResource $resource): array
    {
        $row = $this->conn->executeQuery(
            $this->dialect->selectForUpdateSql(),
            ['lock_key' => $resource->key()],
        )->fetchAssociative();
        if (!is_array($row)) {
            throw new LockUnavailable('fence_mismatch', '锁行缺失：' . $resource->key());
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function rowMatches(array $row, DatabaseLease $lease): bool
    {
        $token = $row['lease_token'];
        if (is_resource($token)) {
            $token = stream_get_contents($token);
        }

        $fence = $row['fence_token'];
        if (!is_int($fence) && !(is_string($fence) && ctype_digit($fence))) {
            return false;
        }

        return $row['owner_id'] === $lease->ownerId()
            && $token === $lease->token()
            && (int) $fence === $lease->fenceToken();
    }

    /** @param array<string, mixed> $row */
    private function assertRowMatches(array $row, DatabaseLease $lease): void
    {
        if (!$this->rowMatches($row, $lease)) {
            throw new LockUnavailable('fence_mismatch', '锁三件套不匹配，租约已易主或失效：' . $lease->resource()->key());
        }
    }

    private static function addMs(\DateTimeImmutable $time, int $ms): \DateTimeImmutable
    {
        return $time->modify('+' . $ms . ' milliseconds');
    }

    private function assertResource(LockResource $resource): void
    {
        $registered = $this->registry->resource($resource->key());
        if (!$registered->isDatabase() || !$resource->isDatabase()) {
            throw new LockUnavailable('cross_backend', '资源权威后端不是数据库：' . $resource->key());
        }
    }

    private function assertTtl(int $ttlMs): void
    {
        if ($ttlMs < self::MIN_TTL_MS || $ttlMs > self::MAX_TTL_MS) {
            throw new \InvalidArgumentException('数据库租约 ttlMs 超出 5000-60000ms 范围');
        }
    }

    private function dbNow(): \DateTimeImmutable
    {
        $value = $this->conn->executeQuery($this->dialect->nowSql())->fetchOne();

        return $this->parseTime($value) ?? throw new LockUnavailable('grant_unknown', '数据库时间读取失败');
    }

    /**
     * 当前物理主库会话代次。MySQL 用 server_uuid + 启动秒 + connection_id，
     * PostgreSQL 用 postmaster 启动时间 + backend pid + backend_start；进程重启或
     * 会话重建后代次必然改变，无法可靠证明时直接失败，不用应用侧时间或连接对象猜测。
     */
    private function sessionGeneration(): string
    {
        if ($this->dialect === LockDialect::Mysql) {
            $row = $this->conn->executeQuery(
                'SELECT @@server_uuid AS server_uuid, CONNECTION_ID() AS connection_id,'
                . ' UNIX_TIMESTAMP() AS now_epoch,'
                . ' @@global.read_only AS read_only, @@global.super_read_only AS super_read_only',
            )->fetchAssociative();
            if (!is_array($row)) {
                throw new LockUnavailable('grant_unknown', 'MySQL 会话代次读取失败');
            }
            $readOnly = $row['read_only'] ?? null;
            $superReadOnly = $row['super_read_only'] ?? null;
            $readOnlyOff = $readOnly === 0 || $readOnly === '0';
            $superWritable = $superReadOnly === 0 || $superReadOnly === '0';
            if (!$readOnlyOff || !$superWritable) {
                throw new LockUnavailable('cross_backend', 'MySQL 当前会话不是可写主库');
            }
            $statusRow = $this->conn->executeQuery("SHOW GLOBAL STATUS LIKE 'UPTIME'")->fetchNumeric();
            $uuid = $row['server_uuid'] ?? null;
            $connectionId = $row['connection_id'] ?? null;
            $nowEpoch = $row['now_epoch'] ?? null;
            $uptime = is_array($statusRow) ? ($statusRow[1] ?? null) : null;
            if (!is_string($uuid) || $uuid === ''
                || (!is_int($connectionId) && !(is_string($connectionId) && ctype_digit($connectionId)))
                || (!is_int($nowEpoch) && !(is_string($nowEpoch) && ctype_digit($nowEpoch)))
                || (!is_int($uptime) && !(is_string($uptime) && ctype_digit($uptime)))
            ) {
                throw new LockUnavailable('grant_unknown', 'MySQL 会话代次字段无法证明');
            }
            $bootEpoch = (int) $nowEpoch - (int) $uptime;

            return 'mysql:' . hash('sha256', $uuid . ':' . $bootEpoch . ':' . (int) $connectionId);
        }

        $row = $this->conn->executeQuery(
            'SELECT pg_postmaster_start_time()::text AS postmaster_start, pg_backend_pid() AS backend_pid,'
            . ' (SELECT backend_start::text FROM pg_stat_activity WHERE pid = pg_backend_pid()) AS backend_start,'
            . ' pg_is_in_recovery() AS in_recovery',
        )->fetchAssociative();
        if (!is_array($row)) {
            throw new LockUnavailable('grant_unknown', 'PostgreSQL 会话代次读取失败');
        }
        $inRecovery = $row['in_recovery'] ?? true;
        if ($inRecovery === true || $inRecovery === 't' || $inRecovery === 'true' || $inRecovery === 1 || $inRecovery === '1') {
            throw new LockUnavailable('cross_backend', 'PostgreSQL 当前会话不是物理写主');
        }
        foreach (['postmaster_start', 'backend_pid', 'backend_start'] as $field) {
            if (!is_string($row[$field] ?? null) && !is_int($row[$field] ?? null)) {
                throw new LockUnavailable('grant_unknown', 'PostgreSQL 会话代次字段无法证明');
            }
        }

        return 'pgsql:' . hash(
            'sha256',
            (string) $row['postmaster_start'] . ':' . (string) $row['backend_pid'] . ':' . (string) $row['backend_start'],
        );
    }

    private function parseTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if ($this->dialect === LockDialect::Mysql) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $value, new \DateTimeZone('UTC'));
            if (!$parsed instanceof \DateTimeImmutable) {
                $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
            }

            return $parsed instanceof \DateTimeImmutable ? $parsed : null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** 数据库时间截断到毫秒再显式写入：PG 带时区，MySQL 按 UTC  naive 串。 */
    private function formatTime(\DateTimeImmutable $time): string
    {
        if ($this->dialect === LockDialect::Mysql) {
            return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        }

        return $time->format('Y-m-d H:i:s.vP');
    }

    private function assertStandaloneTransaction(string $operation): void
    {
        if ($this->conn->isTransactionActive()) {
            throw new LockUnavailable(
                'transaction_nested',
                '数据库租约' . $operation . '必须拥有最终提交边界，禁止嵌在外层事务内',
            );
        }
    }

    private function rollbackQuietly(): void
    {
        try {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        } catch (\Throwable) {
            // 回滚失败说明会话已不可靠，由调用侧弃用会话
        }
    }

    /** 结果不明的会话不得再复用：关闭物理连接，下次取用重建。 */
    private function discardSession(): void
    {
        try {
            $this->conn->close();
        } catch (\Throwable) {
            // 已断开即达到弃用目的
        }
    }
}
