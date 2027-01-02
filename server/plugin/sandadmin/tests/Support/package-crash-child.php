<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 子进程执行带迁移的升级，应在执行迁移前被拒绝并以 1 退出。
// 迁移端口一旦被调用就按 75 退出：说明拒绝没有赶在动库之前。
//   php package-crash-child.php <db-url> <repo-dir> <work-dir> <zip>

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Package\ContractAssemblyPort;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryLeasePort;
use Sandadmin\Module\Package\MigrationConnectionFactory;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Module\Package\RunnerMigrationPort;

require dirname(__DIR__) . '/bootstrap.php';

[, $url, $repoDir, $workDir, $zip] = $argv;
$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
$lease = new MemoryLeasePort();
$executor = new PackageExecutor(
    new DbalPluginRegistry($connection, $lease),
    $repoDir,
    $repoDir . '/server/plugin',
    $workDir,
    PluginDatabaseFacts::probe($connection),
    $repoDir . '/server/build-manifest.json',
    leasePort: $lease,
    migrationPort: new RunnerMigrationPort(new class () implements MigrationConnectionFactory {
        public function connect(string $connectionName): Connection
        {
            exit(75);
        }
    }),
    assemblyPort: new ContractAssemblyPort(),
);
$result = $executor->upgrade($zip, null, allowUnsigned: true);
fwrite(STDERR, $result['error_code'] . "\n" . implode("\n", $result['problems']) . "\n");
exit($result['result'] === 'ok' ? 0 : 1);
