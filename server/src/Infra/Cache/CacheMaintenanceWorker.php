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
     * 预热写入：受保护事务内消费雪花号、逐批落库，整批校验数量与字节后
     * 写激活哨兵。供部署步骤经 CLI/签名清单驱动；本进程发现 Redis 故障
     * 或发号不可用时停止预热，正常 Redis 命中不受影响。
     *
     * @param list<array{business_key: string, payload: string|null}> $entries
     * @param array{domain?: mixed, schema_version?: mixed, dataset_digest?: mixed, max_entries?: mixed, max_bytes?: mixed} $allowEntry
     */
    public function prewarm(
        Connection $conn,
        DatabaseLeaseLock $lock,
        array $allowEntry,
        string $deployment,
        string $namespace,
        array $entries,
        int $ttlSeconds = 1800,
    ): void {
        if ($ttlSeconds < 60 || $ttlSeconds > 7200) {
            throw new \InvalidArgumentException('预热 DB TTL 超出 60-7200 秒范围');
        }
        $maxEntries = is_int($allowEntry['max_entries'] ?? null) ? $allowEntry['max_entries'] : 5000;
        $maxBytes = is_int($allowEntry['max_bytes'] ?? null) ? $allowEntry['max_bytes'] : 64 * 1024 * 1024;
        if (count($entries) > $maxEntries) {
            throw new \InvalidArgumentException('预热条目数超过白名单上限');
        }
        $lease = $lock->acquire(LockResource::create('host.cache.prewarm', LockResource::BACKEND_DATABASE));
        if (!$lease instanceof DatabaseLease) {
            throw new LockUnavailable('busy', '预热租约被占用');
        }
        $store = new DatabaseCacheStore($conn);
        $bytes = 0;
        try {
            foreach (array_chunk($entries, self::PREWARM_BATCH) as $chunk) {
                $clock = hrtime(true) / 1e9;
                if ($lease->expired($clock)) {
                    $lease = $lock->renew($lease);
                }
                $conn->beginTransaction();
                try {
                    $lock->guard($lease, $conn);
                    $rows = [];
                    foreach ($chunk as $entry) {
                        $prepared = PreparedCacheKey::create($allowEntry, $deployment, $namespace, $entry['business_key']);
                        $payload = $entry['payload'];
                        if (is_string($payload)) {
                            CacheValue::payload($payload);
                            $bytes += strlen($payload);
                        }
                        $rows[] = [
                            // 新建键在受保护事务内消费雪花号；同键刷新由 storeRows 保留原 id
                            'id' => SnowflakeRuntime::next(),
                            'digest' => $prepared->key()->digest(),
                            'payload' => $payload,
                            'ttl_seconds' => $ttlSeconds,
                        ];
                    }
                    if ($bytes > $maxBytes) {
                        throw new LockUnavailable('budget_exceeded', '预热字节数超过白名单上限');
                    }
                    $store->storeRows($rows);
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
                // 限速：每批 100 键至少间隔一秒，每秒至多 100 键
                usleep(1_000_000);
            }
            // 整批落库后写激活哨兵：未完成的批次没有哨兵，兜底读一律拒绝
            $first = $entries[0] ?? null;
            if (is_array($first)) {
                $prepared = PreparedCacheKey::create($allowEntry, $deployment, $namespace, $first['business_key']);
                $conn->beginTransaction();
                try {
                    $lock->guard($lease, $conn);
                    $store->storeRows([[
                        'id' => SnowflakeRuntime::next(),
                        'digest' => $prepared->activationKey()->digest(),
                        'payload' => json_encode(['activated' => true], JSON_THROW_ON_ERROR),
                        'ttl_seconds' => $ttlSeconds,
                    ]]);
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
            }
        } finally {
            try {
                $lock->release($lease);
            } catch (\Throwable) {
                // 释放失败由租约到期收敛
            }
        }
    }

    /** @return array<array-key, mixed> */
    private function lockEntries(): array
    {
        $config = function_exists('config') ? config('locks.resources', []) : [];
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
