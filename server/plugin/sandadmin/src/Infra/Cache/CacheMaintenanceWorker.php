<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockDialect;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;
use support\Log;
use Workerman\Timer;

/**
 * 缓存维护进程：每 60s 持 host.cache.cleanup 数据库租约做 TTL 清理，
 * 每批 200 行、单轮最多五批，每批独立事务并在批首批末各做一次 fencing
 * 核验；零行即结束，出错终止本轮，连续三轮失败告警。缓存硬删，锁行从不
 * TTL 清行。sand_system_auth_throttle 的独立留存清理明确不归本进程（本期未实现）。
 * 预热仅在显式授权 manifest 存在且 Redis 健康时进行，故障期间暂停。
 */
final class CacheMaintenanceWorker
{
    private const INTERVAL_SECONDS = 60;
    private const MAX_BATCHES = 5;
    private const BATCH_SIZE = 200;
    private const PREWARM_BATCH = 100;

    private int $consecutiveFailures = 0;

    public function onWorkerStart(object $worker): void
    {
        if (!class_exists(Timer::class)) {
            throw new \RuntimeException('CacheMaintenanceWorker 需要 Workerman\\Timer，请在 webman 进程内启动');
        }
        Timer::add(self::INTERVAL_SECONDS, function (): void {
            $this->sweep();
        });
    }

    /** 单轮清理：组装依赖、领租约、跑批、释放。每一步失败都只结束本轮。 */
    private function sweep(): void
    {
        try {
            $database = ProcessDatabase::fromWebman();
            if (!$database instanceof ProcessDatabase) {
                return;
            }
            $conn = $database->dbal();
            $registry = LockRegistry::fromArray($this->lockEntries());
            $ownerId = $this->ownerId();
            $lock = new DatabaseLeaseLock($conn, $registry, $ownerId);
            $resource = $registry->resource('host.cache.cleanup');
            $lease = $lock->acquire($resource);
            if (!$lease instanceof DatabaseLease) {
                return;
            }
            try {
                $this->runBatches($conn, $lock, $lease);
                $this->consecutiveFailures = 0;
            } catch (\Throwable $error) {
                $this->consecutiveFailures++;
                if ($this->consecutiveFailures >= 3) {
                    $this->alarm('缓存清理连续 ' . $this->consecutiveFailures . ' 轮失败：' . $error->getMessage());
                }
            } finally {
                try {
                    $lock->release($lease);
                } catch (\Throwable) {
                    // 释放失败由租约到期收敛，下一周期重新领取
                }
            }
        } catch (\Throwable $error) {
            error_log('cache maintenance sweep 异常 ' . $error::class . ': ' . $error->getMessage());
        }
    }

    /** @throws LockUnavailable|\Throwable */
    private function runBatches(Connection $conn, DatabaseLeaseLock $lock, DatabaseLease $lease): void
    {
        $store = new DatabaseCacheStore($conn);
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $clock = hrtime(true) / 1e9;
            if ($lease->expired($clock)) {
                throw new LockUnavailable('expired', '缓存清理租约已到期，禁止继续写批');
            }
            if ($lease->shouldRenew($clock)) {
                $lease = $lock->renew($lease);
            }
            $conn->beginTransaction();
            try {
                // 批首 fencing：核验三件套与未到期后才许删
                $lock->guard($lease, $conn);
                $deleted = $store->deleteExpiredBatch(self::BATCH_SIZE);
                // 批末 fencing：提交前再核验，结果不明禁止重放业务
                $lock->guard($lease, $conn);
                $conn->commit();
            } catch (\Throwable $error) {
                try {
                    if ($conn->isTransactionActive()) {
                        $conn->rollBack();
                    }
                } catch (\Throwable) {
                    // 回滚失败按本轮失败处理
                }
                throw $error;
            }
            if ($deleted === 0) {
                return;
            }
        }
    }

    /**
     * 预热写入：只消费已签核白名单数据集；入口必须先证明 Redis 健康。
     * 同版本重跑先撤掉旧激活哨兵，逐批落库后复读全部数据键、载荷摘要与有效期，
     * 全部相符才写激活记录；任何失败都尽力撤除激活记录，半批预热保持不可读。
     *
     * @param list<array<string, mixed>> $entries 调用方原始输入；本方法先核验 business_key/payload 形状
     * @param RedisHealthProbe $redisHealthy Redis 健康探针，必须显式返回 true
     */
    public function prewarm(
        Connection $conn,
        DatabaseLeaseLock $lock,
        CachePrewarmDataset $dataset,
        string $deployment,
        string $namespace,
        array $entries,
        RedisHealthProbe $redisHealthy,
        int $ttlSeconds = 1800,
    ): void {
        $allowEntry = $dataset->entry();
        $activationKey = PreparedCacheKey::create(
            $allowEntry,
            $deployment,
            $namespace,
            PreparedCacheKey::ACTIVATION_SENTINEL,
        )->activationKey();
        $activationDigest = $activationKey->digest();
        try {
            if ($ttlSeconds < 60 || $ttlSeconds > 7200) {
                throw new \InvalidArgumentException('预热 DB TTL 超出 60-7200 秒范围');
            }
            if ($entries === []) {
                throw new \InvalidArgumentException('预热条目不能为空');
            }
            try {
                $redisReady = $redisHealthy->isHealthy();
            } catch (\Throwable $error) {
                throw new LockUnavailable('redis_unhealthy', '预热入口无法证明 Redis 健康', $error);
            }
            if ($redisReady !== true) {
                throw new LockUnavailable('redis_unhealthy', '预热入口确认 Redis 不健康，禁止写 DB 兜底副本');
            }
            if (count($entries) > $dataset->maxEntries()) {
                throw new \InvalidArgumentException('预热条目数超过白名单上限');
            }

            $bytes = 0;
            $expectedRows = [];
            $seenKeys = [];
            foreach ($entries as $index => $entry) {
                $businessKey = $entry['business_key'] ?? null;
                $payload = $entry['payload'] ?? null;
                if (!is_string($businessKey) || $businessKey === '' || (!is_string($payload) && $payload !== null)) {
                    throw new \InvalidArgumentException('预热条目必须是 business_key + string|null payload');
                }
                if (isset($seenKeys[$businessKey])) {
                    throw new \InvalidArgumentException('预热业务键重复：' . $businessKey);
                }
                $seenKeys[$businessKey] = true;
                if (is_string($payload)) {
                    CacheValue::payload($payload);
                    $bytes += strlen($payload);
                }
                $prepared = PreparedCacheKey::create($allowEntry, $deployment, $namespace, $businessKey);
                $expectedRows[] = [
                    'index' => $index,
                    'digest' => $prepared->key()->digest(),
                    'payload' => $payload,
                ];
            }
            if ($bytes > $dataset->maxBytes()) {
                throw new LockUnavailable('budget_exceeded', '预热字节数超过白名单上限');
            }
            $actualDigest = CachePrewarmDataset::computeDatasetDigest($entries);
            if ($actualDigest !== $dataset->datasetDigest()) {
                throw new \InvalidArgumentException('预热候选全量载荷摘要与签核 dataset_digest 不一致');
            }
        } catch (\Throwable $error) {
            // 同版本重跑即使在入口校验失败，也必须尽力撤掉旧激活，不留可读残态
            $this->deleteActivationBestEffort($conn, $lock, $activationDigest);
            throw $error;
        }

        $lease = $lock->acquire(LockResource::create('host.cache.prewarm', LockResource::BACKEND_DATABASE));
        if (!$lease instanceof DatabaseLease) {
            throw new LockUnavailable('busy', '预热租约被占用');
        }
        $store = new DatabaseCacheStore($conn);
        try {
            // 同发布版本重跑（含 A+B -> A 缩集）先撤该发布版唯一激活哨兵：
            // 旧摘要对应的激活记录立刻失效，此后任何失败都不会留下可读残态。
            $this->deleteActivation($conn, $lock, $lease, $store, $activationDigest);
            foreach (array_chunk($expectedRows, self::PREWARM_BATCH) as $chunk) {
                $clock = hrtime(true) / 1e9;
                if ($lease->expired($clock)) {
                    throw new LockUnavailable('expired', '预热租约已到期，禁止继续写批');
                }
                if ($lease->shouldRenew($clock)) {
                    $lease = $lock->renew($lease);
                }
                $conn->beginTransaction();
                try {
                    $lock->guard($lease, $conn);
                    $rows = [];
                    foreach ($chunk as $entry) {
                        $rows[] = [
                            // 新建键在受保护事务内消费雪花号；同键刷新由 storeRows 保留原 id
                            'id' => SnowflakeRuntime::next(),
                            'digest' => $entry['digest'],
                            'payload' => $entry['payload'],
                            'ttl_seconds' => $ttlSeconds,
                        ];
                    }
                    $store->storeRows($rows);
                    $lock->guard($lease, $conn);
                    $conn->commit();
                } catch (\Throwable $error) {
                    $this->rollbackActive($conn);
                    throw $error;
                }
                // 限速：每批 100 键至少间隔一秒，每秒至多 100 键
                usleep(1_000_000);
            }

            $this->assertPrewarmedRows($conn, $store, $expectedRows, $ttlSeconds);
            $payloadDigest = hash('sha256', implode('', array_map(
                static fn (array $entry): string => $entry['digest'] . "\n" . (is_string($entry['payload']) ? hash('sha256', $entry['payload'], true) : "\0"),
                $expectedRows,
            )));
            $approvedKeyDigests = array_map(
                static fn (array $entry): string => bin2hex($entry['digest']),
                $expectedRows,
            );
            sort($approvedKeyDigests, SORT_STRING);
            $batchId = bin2hex(random_bytes(16));
            $activationPayload = json_encode([
                'activated' => true,
                'batch_id' => $batchId,
                'release_version' => $dataset->releaseVersion(),
                'dataset_digest' => $dataset->datasetDigest(),
                'key_count' => count($expectedRows),
                'payload_sha256' => $payloadDigest,
                'approved_key_digests' => $approvedKeyDigests,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            $conn->beginTransaction();
            try {
                $lock->guard($lease, $conn);
                $store->storeRows([[
                    'id' => SnowflakeRuntime::next(),
                    'digest' => $activationDigest,
                    'payload' => $activationPayload,
                    'ttl_seconds' => $ttlSeconds,
                ]]);
                $lock->guard($lease, $conn);
                $conn->commit();
            } catch (\Throwable $error) {
                $this->rollbackActive($conn);
                throw $error;
            }
        } catch (\Throwable $error) {
            $this->deleteActivationQuietly($conn, $lock, $lease, $store, $activationDigest);
            throw $error;
        } finally {
            try {
                $lock->release($lease);
            } catch (\Throwable) {
                // 释放失败由租约到期收敛
            }
        }
    }

    /** @param list<array{index: int, digest: string, payload: string|null}> $expectedRows */
    private function assertPrewarmedRows(Connection $conn, DatabaseCacheStore $store, array $expectedRows, int $ttlSeconds): void
    {
        $digests = array_map(static fn (array $entry): string => $entry['digest'], $expectedRows);
        $rows = $store->findRows($digests);
        if (count($rows) !== count($expectedRows)) {
            throw new LockUnavailable('prewarm_verify_failed', '预热复读键数量不符，禁止写激活记录');
        }
        $dialect = LockDialect::fromConnection($conn);
        $nowValue = $conn->executeQuery($dialect->nowSql())->fetchOne();
        $now = $this->parseDatabaseTime($nowValue, $dialect);
        if (!$now instanceof \DateTimeImmutable) {
            throw new LockUnavailable('prewarm_verify_failed', '预热复读无法读取数据库时间');
        }
        foreach ($expectedRows as $expected) {
            $row = $rows[bin2hex($expected['digest'])] ?? null;
            if (!is_array($row)) {
                throw new LockUnavailable('prewarm_verify_failed', '预热复读缺少数据键');
            }
            $payload = $row['payload'] ?? null;
            if (is_resource($payload)) {
                $payload = stream_get_contents($payload);
            }
            if ($payload !== $expected['payload']) {
                throw new LockUnavailable('prewarm_verify_failed', '预热复读载荷摘要不符');
            }
            $expire = $this->parseDatabaseTime($row['expire_time'] ?? null, $dialect);
            if (!$expire instanceof \DateTimeImmutable || $expire <= $now) {
                throw new LockUnavailable('prewarm_verify_failed', '预热复读发现无有效期或已过期键');
            }
            $upper = $now->modify('+' . ($ttlSeconds + 5) . ' seconds');
            if ($expire > $upper) {
                throw new LockUnavailable('prewarm_verify_failed', '预热复读发现有效期超出授权 TTL');
            }
        }
    }

    private function parseDatabaseTime(mixed $value, LockDialect $dialect): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if ($dialect === LockDialect::Mysql) {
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

    /** 入口校验失败时另取短租约撤旧激活；拿不到租约说明另有持有人在跑，不能强撤。 */
    private function deleteActivationBestEffort(Connection $conn, DatabaseLeaseLock $lock, string $digest): void
    {
        try {
            $lease = $lock->acquire(LockResource::create('host.cache.prewarm', LockResource::BACKEND_DATABASE));
            if (!$lease instanceof DatabaseLease) {
                return;
            }
            try {
                $this->deleteActivation($conn, $lock, $lease, new DatabaseCacheStore($conn), $digest);
            } finally {
                try {
                    $lock->release($lease);
                } catch (\Throwable) {
                    // 释放失败由租约到期收敛
                }
            }
        } catch (\Throwable) {
            // 清理动作不能覆盖入口校验的原始失败
        }
    }

    private function deleteActivation(
        Connection $conn,
        DatabaseLeaseLock $lock,
        DatabaseLease $lease,
        DatabaseCacheStore $store,
        string $digest,
    ): void {
        $conn->beginTransaction();
        try {
            $lock->guard($lease, $conn);
            $store->deleteRows([$digest]);
            $lock->guard($lease, $conn);
            $conn->commit();
        } catch (\Throwable $error) {
            $this->rollbackActive($conn);
            throw $error;
        }
    }

    private function deleteActivationQuietly(
        Connection $conn,
        DatabaseLeaseLock $lock,
        DatabaseLease $lease,
        DatabaseCacheStore $store,
        string $digest,
    ): void {
        try {
            $this->deleteActivation($conn, $lock, $lease, $store, $digest);
        } catch (\Throwable) {
            // 清理失败不能覆盖原始失败；锁 ttl 到期后下一轮重跑会先再次撤场
        }
    }

    private function rollbackActive(Connection $conn): void
    {
        try {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
        } catch (\Throwable) {
            // 回滚失败按本轮失败处理
        }
    }

    /** @return array<array-key, mixed> */
    private function lockEntries(): array
    {
        $config = function_exists('config') ? config('plugin.sandadmin.locks.resources', []) : [];
        // 裸 CLI/测试没有 config 函数时退回静态最小登记，形状与 config/locks.php 一致
        if (!is_array($config) || $config === []) {
            return [
                'host.cache.prewarm' => ['backend' => 'database'],
                'host.cache.cleanup' => ['backend' => 'database'],
                'host.cache.prepare' => ['backend' => 'advisory'],
                'cache.rebuild:' => ['backend' => 'redis'],
            ];
        }

        return $config;
    }

    private function ownerId(): string
    {
        return substr(hash('sha256', 'cache-maintenance:' . getmypid() . ':' . hrtime(true)), 0, 32);
    }

    private function alarm(string $message): void
    {
        try {
            Log::channel('default')->warning($message);
        } catch (\Throwable) {
            error_log($message);
        }
    }
}
