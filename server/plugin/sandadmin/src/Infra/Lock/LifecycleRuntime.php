<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/** 生产生命周期锁装配口：统一读取编译锁登记，不在各业务入口手工拼装平行实现。 */
final class LifecycleRuntime
{
    public static function ownerId(string $executorName): string
    {
        if ($executorName === '') {
            throw new \InvalidArgumentException('executorName 不能为空');
        }

        return substr(hash('sha256', $executorName), 0, 32);
    }

    public static function coordinator(Connection $connection, string $executorName): LifecycleCoordinator
    {
        $registry = self::registry();
        $ownerId = self::ownerId($executorName);
        $backend = new DatabaseLeaseBackend(
            $connection,
            new DatabaseLeaseLock($connection, $registry, $ownerId),
        );

        return new LifecycleCoordinator(
            $backend,
            $registry,
            new DatabaseFlightGate($connection),
            self::policy(),
            new ExecutorLiveness(),
            new LockOrderGuard(),
        );
    }

    public static function flightGate(Connection $connection): DatabaseFlightGate
    {
        return new DatabaseFlightGate($connection);
    }

    public static function registry(): LockRegistry
    {
        $config = self::config();
        $resources = $config['resources'] ?? null;
        if (!is_array($resources)) {
            throw new LockUnavailable('unregistered', '锁登记配置缺少 resources');
        }

        return LockRegistry::fromArray($resources);
    }

    public static function policy(): LifecycleLeasePolicy
    {
        $config = self::config();
        $lifecycle = $config['lifecycle'] ?? [];
        if (!is_array($lifecycle)) {
            throw new LockUnavailable('unregistered', '锁登记配置 lifecycle 形状非法');
        }

        return LifecycleLeasePolicy::fromArray($lifecycle);
    }

    /** @return array<array-key, mixed> */
    private static function config(): array
    {
        $config = function_exists('config') ? config('plugin.sandadmin.locks', []) : [];
        if (!is_array($config) || $config === []) {
            // 裸 CLI/测试没有 config 函数时退回与 config/locks.php 一致的最小登记。
            $config = [
                'resources' => [
                    'host.cache.prewarm' => ['backend' => 'database'],
                    'host.cache.cleanup' => ['backend' => 'database'],
                    'host.cache.prepare' => ['backend' => 'advisory'],
                    'cache.rebuild:*' => ['backend' => 'redis'],
                    'host.plugin.lifecycle' => ['backend' => 'database'],
                    'host.plugin.release' => ['backend' => 'database'],
                ],
                'lifecycle' => [
                    'ttl_ms' => 30000,
                    'renew_interval_ms' => 5000,
                    'heartbeat_interval_ms' => 5000,
                    'heartbeat_warn_ms' => 15000,
                    'migration_wait_ms' => 5000,
                    'allow_queue' => false,
                ],
            ];
        }

        return $config;
    }
}
