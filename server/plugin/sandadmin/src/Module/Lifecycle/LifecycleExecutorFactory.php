<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Module\Package\DbalLeasePort;
use Sandadmin\Module\Package\DbalLifecycleExecutionAuthorizer;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;

/** 生产进程统一构造 N07 生命周期执行器，避免网页 Worker 与 CLI 各自拼一套入口。 */
final class LifecycleExecutorFactory
{
    public static function create(
        Connection $connection,
        ?string $executorId = null,
        ?string $repoRoot = null,
    ): PackageExecutor {
        $executorId ??= 'lifecycle-worker-' . (getmypid() ?: 1);
        $repoRoot ??= self::repoRoot();
        $pluginDir = $repoRoot . '/server/plugin';
        $workDir = $repoRoot . '/server/runtime/package-ops';
        foreach ([$workDir, $repoRoot . '/server/runtime/package-trust'] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('lifecycle work directory unavailable: ' . $dir);
            }
        }
        try {
            $native = $connection->getNativeConnection();
            if ($native instanceof \PDO) {
                LegacyIdPolicy::mountPdo($native);
            }
        } catch (\Throwable) {
            // 测试连接或非 PDO 包装不影响执行器构造；真实生产连接缺失时会在首次执行 fail-closed。
        }

        $dialect = SqlDialect::fromConnection($connection);
        $driver = $dialect->isMysql() ? 'mysql' : 'pgsql';
        $queue = new DbalLifecycleQueue($connection);
        $registry = new DbalPluginRegistry($connection);
        $configured = function_exists('config') ? config('plugin.sandadmin.locks.resources', []) : [];
        // 裸 CLI/测试进程虽有 config() 辅助函数但未装配插件配置；静态最小登记与 config/locks.php 中生命周期资源一致。
        $resources = is_array($configured) && $configured !== []
            ? $configured
            : ['host.plugin.lifecycle' => ['backend' => 'database']];
        $lockRegistry = LockRegistry::fromArray($resources);
        $resource = $lockRegistry->resource('host.plugin.lifecycle');
        $ownerId = substr(hash('sha256', $executorId . '|' . (string) getmypid() . '|' . bin2hex(random_bytes(8))), 0, 32);
        $leasePort = new DbalLeasePort(new DatabaseLeaseLock($connection, $lockRegistry, $ownerId), $resource);

        return new PackageExecutor(
            $registry,
            $repoRoot,
            $pluginDir,
            $workDir,
            $driver,
            BuildKind::manifestPathForRoot($repoRoot),
            null,
            $queue,
            $leasePort,
            null,
            null,
            null,
            $executorId,
            new DbalLifecycleExecutionAuthorizer($connection),
        );
    }

    private static function repoRoot(): string
    {
        $env = getenv('SAND_REPO_ROOT');
        if (is_string($env) && trim($env) !== '') {
            return rtrim($env, '/');
        }

        return dirname(__DIR__, 6);
    }
}
