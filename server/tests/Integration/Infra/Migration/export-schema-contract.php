<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationSchema;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

/**
 * 单版本结构快照导出壳：只连接事先授权的参考目标并输出 format_version=1
 * 候选片段到 stdout。它只是新版本人工复核材料；已发布 0001–0007 的权威
 * 清单必须由 build-reference-schema-contract.php 在干净库重放迁移并演练 down 生成。
 */
function exportUsage(): void
{
    fwrite(STDERR, "用法：APP_ENV=test php tests/Integration/Infra/Migration/export-schema-contract.php --version=0008\n");
}

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--version=(\d{4})$/', $arg, $match) === 1) {
        $options['version'] = $match[1];
        continue;
    }
    exportUsage();
    exit(2);
}
if (!isset($options['version'])) {
    exportUsage();
    exit(2);
}
$url = getenv('SAND_TEST_DB_URL');
if (!is_string($url) || $url === '') {
    fwrite(STDERR, "缺少 SAND_TEST_DB_URL；本脚本不拼默认连接，也不创建数据库\n");
    exit(2);
}
if (MigrationDownPolicy::normalizeEnvironment((string) (getenv('APP_ENV') ?: '')) !== 'test') {
    fwrite(STDERR, "结构清单导出只允许在 APP_ENV=test 的授权参考目标运行\n");
    exit(2);
}

try {
    $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
    $dialect = MigrationDialect::fromConnection($conn);
    $target = MigrationDownPolicy::probeTarget($conn, $dialect);
    $objects = MigrationSchema::probeObjects($conn, $dialect);
    $managedKeys = array_keys($objects);
    sort($managedKeys, SORT_STRING);
    $document = [
        'format_version' => 1,
        'dialect' => $dialect->value,
        'namespaces' => [
            'host' => [
                'managed_objects' => $managedKeys,
                'down_terminal' => [],
                'files' => [],
                'historical_variants' => [],
                'versions' => [
                    $options['version'] => [
                        'complete' => false,
                        'evidence' => 'candidate-only-requires-independent-review',
                        'source_target' => $target,
                        'objects' => $objects,
                    ],
                ],
            ],
        ],
    ];
    echo MigrationSchema::encodeCanonical($document);
    $conn->close();
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, "结构清单导出失败：" . $error::class . "\n");
    exit(1);
}
