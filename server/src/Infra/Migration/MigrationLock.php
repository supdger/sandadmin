<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 迁移锁：PostgreSQL 用会话级 advisory lock，MySQL 用按实际库名派生的命名锁。
 * 锁、目录探测、SQL 与记账都固定在同一非持久物理会话；释放返回值不可判定时按结果未知处理。
 */
final class MigrationLock
{
    private readonly int $key;
    private ?MigrationDialect $dialect = null;
    private bool $held = false;
    private ?string $sessionId = null;

    public function __construct(private readonly Connection $conn)
    {
        // 60 位以内的正数键，保证落在 bigint 正数域
        $this->key = (int) hexdec(substr(hash('sha256', 'sandadmin:migration-lock'), 0, 15));
    }

    public function key(): int
    {
        return $this->key;
    }

    /**
     * MySQL 命名锁全实例共享、上限 64 字符：拼库名做按库隔离，超长退化为哈希后缀。
     */
    public static function mysqlLockName(string $database): string
    {
        $prefix = 'sandadmin:migration-lock';
        if ($database === '') {
            return $prefix;
        }
        $candidate = $prefix . ':' . $database;
        if (strlen($candidate) <= 64) {
            return $candidate;
        }

        return $prefix . ':' . substr(hash('sha256', $database), 0, 16);
    }

    /**
     * @throws MigrationBusyException 锁明确由其他会话持有时
     */
    public function acquire(): void
    {
        if ($this->held) {
            $this->assertOwnership();

            return;
        }
        $dialect = $this->dialect();
        if ($dialect === MigrationDialect::Mysql) {
            $this->acquireMysql();
        } else {
            $got = $this->conn->executeQuery(
                $dialect->lockAcquireSql(),
                ['key' => $this->key],
            )->fetchOne();
            if ($got === false || $got === 'f' || $got === 0 || $got === '0') {
                throw new MigrationBusyException(
                    '迁移锁被另一执行者持有，按约定不排队、直接退出'
                );
            }
            if ($got !== true && $got !== 't' && $got !== 1 && $got !== '1') {
                throw new MigrationException('迁移锁获取返回值不可判定，拒绝执行');
            }
        }
        $this->held = true;
        try {
            $this->sessionId = $this->currentSessionId();
            $this->assertOwnership();
        } catch (\Throwable $error) {
            $this->held = false;
            throw $error;
        }
    }

    public function assertOwnership(): void
    {
        if (!$this->held) {
            throw new MigrationException('迁移锁未由当前会话持有');
        }
        if ($this->sessionId === null || $this->currentSessionId() !== $this->sessionId) {
            throw new MigrationException('迁移锁绑定的原始物理会话已换代，拒绝继续使用');
        }
        if ($this->dialect() === MigrationDialect::Mysql) {
            $row = $this->conn->fetchAssociative(
                'SELECT IS_USED_LOCK(:name) AS owner_id, CONNECTION_ID() AS session_id',
                ['name' => self::mysqlLockName($this->databaseName())],
            );
            $ownerId = is_array($row) ? ($row['owner_id'] ?? null) : null;
            $sessionId = is_array($row) ? ($row['session_id'] ?? null) : null;
            if (!is_array($row)
                || (!is_string($ownerId) && !is_int($ownerId))
                || (!is_string($sessionId) && !is_int($sessionId))
                || (string) $ownerId === ''
                || (string) $ownerId !== (string) $sessionId) {
                throw new MigrationException('MySQL 迁移锁持有状态不可确认或已丢失');
            }

            return;
        }

        [$classId, $objectId] = self::postgresKeyParts($this->key);
        $count = $this->conn->fetchOne(
            "SELECT COUNT(*) FROM pg_locks"
            . " WHERE locktype = 'advisory' AND pid = pg_backend_pid() AND granted"
            . ' AND classid = :classid AND objid = :objid',
            ['classid' => $classId, 'objid' => $objectId],
        );
        if ($count !== 1 && $count !== '1') {
            throw new MigrationException('PostgreSQL advisory 迁移锁持有状态不可确认或已丢失');
        }
    }

    /**
     * 释放必须读取返回值：PG 期望 true，MySQL 期望 1。NULL/失败/不可判定都不是“被占用”。
     */
    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $dialect = $this->dialect();
        if ($dialect === MigrationDialect::Mysql) {
            $released = $this->conn->executeQuery(
                $dialect->lockReleaseSql(),
                ['name' => self::mysqlLockName($this->databaseName())],
            )->fetchOne();
        } else {
            $released = $this->conn->executeQuery(
                $dialect->lockReleaseSql(),
                ['key' => $this->key],
            )->fetchOne();
        }
        if ($released === true || $released === 't' || $released === 1 || $released === '1') {
            $this->held = false;
            $this->sessionId = null;
            try {
                $this->conn->close();
            } catch (\Throwable) {
                // 关闭只是弃用固定物理会话，不改变已经成功释放的事实
            }

            return;
        }
        $this->held = false;
        $this->sessionId = null;
        try {
            $this->conn->close();
        } catch (\Throwable) {
            // 保留释放结果未知这个主错误
        }

        throw new MigrationConsistencyException('迁移锁释放返回值未知，已关闭并弃用当前物理会话');
    }

    /**
     * GET_LOCK(名称, 0)：0 秒超时，拿不到立即返回，不排队。
     */
    private function acquireMysql(): void
    {
        $name = self::mysqlLockName($this->databaseName());
        $got = $this->conn->executeQuery(
            MigrationDialect::Mysql->lockAcquireSql(),
            ['name' => $name],
        )->fetchOne();
        if ($got === 0 || $got === '0') {
            throw new MigrationBusyException(
                '迁移锁被另一执行者持有，按约定不排队、直接退出'
            );
        }
        if ($got !== 1 && $got !== '1') {
            throw new MigrationException('MySQL 迁移锁获取返回值不可判定，拒绝执行');
        }
    }

    /**
     * pg_locks 把 bigint advisory key 拆成两个有符号 32 位整数。
     *
     * @return array{int, int}
     */
    private static function postgresKeyParts(int $key): array
    {
        $classId = intdiv($key, 4294967296);
        $objectId = $key % 4294967296;
        if ($classId >= 2147483648) {
            $classId -= 4294967296;
        }
        if ($objectId >= 2147483648) {
            $objectId -= 4294967296;
        }

        return [$classId, $objectId];
    }

    /**
     * 物理会话标识是连接提供者、锁与执行器共同复核的同一事实；
     * 虚拟连接重连后该值变化即视为原会话已消亡。
     */
    public static function physicalSessionId(Connection $conn, MigrationDialect $dialect): string
    {
        $value = $dialect === MigrationDialect::Mysql
            ? $conn->fetchOne('SELECT CONNECTION_ID()')
            : $conn->fetchOne('SELECT pg_backend_pid()');
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new MigrationException('无法确认迁移锁绑定的物理会话标识');
        }

        return (string) $value;
    }

    private function currentSessionId(): string
    {
        return self::physicalSessionId($this->conn, $this->dialect());
    }

    private function databaseName(): string
    {
        $database = $this->conn->getDatabase();

        return is_string($database) ? $database : '';
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->conn);
    }
}
