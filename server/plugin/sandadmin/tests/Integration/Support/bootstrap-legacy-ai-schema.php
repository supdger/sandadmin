<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\SqlStatementSplitter;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$url = getenv('SAND_TEST_DB_URL');
if (!is_string($url) || $url === '') {
    fwrite(STDERR, "SAND_TEST_DB_URL 缺失，无法铺 legacy AI 集成测试结构\n");
    exit(1);
}

$params = DatabaseUrlParser::parse($url);
$dialect = ($params['driver'] ?? '') === 'pdo_mysql' ? MigrationDialect::Mysql : MigrationDialect::Postgres;
$baseDir = dirname(__DIR__, 3) . '/database/migrations';
$dir = $dialect === MigrationDialect::Mysql ? $baseDir . '/mysql' : $baseDir;
$names = [];
foreach (glob($dir . '/*.sql') ?: [] as $path) {
    $name = basename($path);
    if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $name, $match) !== 1 || str_ends_with($name, '.down.sql')) {
        continue;
    }
    $version = (int) $match[1];
    if ($version >= 15 && $version <= 40) {
        $names[] = $name;
    }
}
sort($names, SORT_STRING);
if (count($names) !== 26) {
    fwrite(STDERR, "legacy AI 冻结迁移数量异常：" . count($names) . "\n");
    exit(1);
}

$conn = DriverManager::getConnection($params);
try {
    foreach ($names as $name) {
        $bytes = file_get_contents($dir . '/' . $name);
        if ($bytes === false) {
            fwrite(STDERR, "legacy AI 冻结迁移不可读：{$name}\n");
            exit(1);
        }
        foreach (SqlStatementSplitter::split($bytes, $dialect) as $statement) {
            $conn->executeStatement($statement);
        }
    }
} finally {
    $conn->close();
}

echo 'legacy AI 集成测试结构已按 0015-0040 原始迁移铺入' . "\n";
