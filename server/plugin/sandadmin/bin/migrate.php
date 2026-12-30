<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

/**
 * 统一迁移执行器入口：升级、回退、查账本，只走 CLI。
 * 用法见 php plugin/sandadmin/bin/migrate.php（无参数打印）。
 * .env 可能外置在宿主树外，这里按安装布局显式加载，config/database.php
 * 的 DB_* 与 DB_MIGRATION_* 分项只对已加载的进程环境生效。
 */

$serverRoot = dirname(__DIR__, 3);

require $serverRoot . '/vendor/autoload.php';

$envFile = \Sandadmin\Module\Setup\SetupLayout::fromServerRoot($serverRoot)->envFile;
if (class_exists(\Dotenv\Dotenv::class) && is_file($envFile)) {
    $envDirectory = dirname($envFile);
    $envName = basename($envFile);
    // 宿主 composer 锁定 phpdotenv 5.x，与 src/Task/TaskCli.php 同口径直接调。
    \Dotenv\Dotenv::createUnsafeImmutable($envDirectory, $envName)->load();
}

// .env 加载之后、首个数据库连接之前：与 support/bootstrap.php 同口径关闭 libpq GSSAPI 协商。
$gssencmode = $serverRoot . '/support/gssencmode.php';
if (is_file($gssencmode)) {
    require_once $gssencmode;
}

exit(\Sandadmin\Infra\Migration\MigrationCommand::main($argv, $serverRoot));
