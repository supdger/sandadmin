<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationTarget;

/** 隔离测试库专用：把当前测试连接登记成插件迁移目标，生产代码没有这条路。 */
final class PluginTargetKit
{
    /** @return \Closure(string, string): MigrationTarget */
    public static function resolver(Connection $connection): \Closure
    {
        return static function (string $namespace, string $migrationDir) use ($connection): MigrationTarget {
            $dialect = MigrationDialect::fromConnection($connection);
            $observed = MigrationDownPolicy::probeTarget($connection, $dialect);

            return MigrationTarget::forPlugin(
                'plugin_test_migration',
                $dialect,
                $observed['server_id'] . '/' . $observed['database'],
                $namespace,
                $migrationDir,
                expectedServerId: $observed['server_id'],
                expectedRole: $observed['role'],
            );
        };
    }
}
