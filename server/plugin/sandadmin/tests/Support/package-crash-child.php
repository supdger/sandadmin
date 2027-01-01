<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 子进程执行升级，迁移提交后立刻退出：模拟登记与契约写入前进程中断。
//   php package-crash-child.php <db-url> <repo-dir> <work-dir> <zip>

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Package\DbalMigrationExecutor;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Tests\Support\HookedMigrationExecutor;
use Sandadmin\Tests\Support\PluginTargetKit;

require dirname(__DIR__) . '/bootstrap.php';

[, $url, $repoDir, $workDir, $zip] = $argv;
$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
$executor = new PackageExecutor(
    new DbalPluginRegistry($connection),
    $repoDir,
    $repoDir . '/server/plugin',
    $workDir,
    PluginDatabaseFacts::probe($connection),
    $repoDir . '/server/build-manifest.json',
    null,
    new HookedMigrationExecutor(
        new DbalMigrationExecutor($connection, 'package-recovery-test', 'phpunit', PluginTargetKit::resolver($connection)),
        static function (): void {
            exit(75);
        },
    ),
);
$result = $executor->upgrade($zip, null, allowUnsigned: true);
fwrite(STDERR, implode("\n", $result['problems']) . "\n");
exit(1);
