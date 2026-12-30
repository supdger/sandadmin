<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 用上一版制品的类读当前数据库：就绪探针与迁移状态。
// 用法：php previous-release-child.php <上一版内核目录> <数据库 URL>

use Sandadmin\Http\HealthController;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;

[, $release, $url] = $argv;
require dirname(__DIR__, 4) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($release): void {
    $file = $release . '/src/' . str_replace('\\', '/', substr($class, strlen('Sandadmin\\'))) . '.php';
    if (str_starts_with($class, 'Sandadmin\\') && is_file($file)) {
        require $file;
    }
}, true, true);

$database = new ProcessDatabase(['url' => $url, 'connect_timeout' => 2]);
$database->beginUse();
$catalog = MigrationCatalog::load(['host' => MigrationCommand::resolveMigrationsDir(
    $release . '/database/migrations',
    MigrationDialect::fromConnection($database->dbal()),
)]);
// 发号许可与数据库内容无关，按就绪注入
$checker = new ReadinessChecker(
    static fn (): bool => ReadinessChecker::isDatabaseWritable($database),
    static fn (): array => ReadinessChecker::migrationStatus($database, $catalog),
    null,
    static fn (): bool => true,
);
$response = (new HealthController(static fn (): string => 'probe', null, $checker))
    ->ready(new support\Request("GET /health/ready HTTP/1.1\r\nHost: example.test\r\n\r\n"));
$report = $checker->check();
$status = (new MigrationRunner($database->dbal(), $catalog, new ManualRecoveryPoint('probe'), 'probe'))->status();

echo json_encode([
    'http_status' => $response->getStatusCode(),
    'current' => $report->currentMigration,
    'expected' => $report->expectedMigration,
    'pending' => count($status['pending']),
], JSON_THROW_ON_ERROR) . "\n";
