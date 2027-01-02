<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 新进程恢复，确保没有复用前次读取结果或物理连接。
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Package\ContractAssemblyPort;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryLeasePort;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Tests\Support\NoopMigrationPort;

require dirname(__DIR__) . '/bootstrap.php';

[, $repoDir] = $argv;
$url = getenv('SAND_MIGRATION_TEST_DB_URL');
if (!is_string($url) || $url === '') {
    fwrite(STDERR, "缺少隔离迁移测试库配置\n");
    exit(1);
}
$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
$lease = new MemoryLeasePort();
$executor = new PackageExecutor(
    new DbalPluginRegistry($connection, $lease),
    $repoDir,
    $repoDir . '/server/plugin',
    $repoDir . '/work',
    PluginDatabaseFacts::probe($connection),
    $repoDir . '/server/build-manifest.json',
    leasePort: $lease,
    migrationPort: new NoopMigrationPort(),
    assemblyPort: new ContractAssemblyPort(),
);
$result = $executor->recover();
fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR) . "\n");
exit($result['result'] === 'ok' ? 0 : 1);
