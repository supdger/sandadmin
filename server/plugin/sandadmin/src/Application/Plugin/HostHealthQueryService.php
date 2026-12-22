<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface;

/** 宿主受控健康摘要查询服务：只读检查数据库连通与宿主迁移账本状态。 */
final readonly class HostHealthQueryService implements HostHealthSummaryQueryInterface
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array{
     *     status: string,
     *     php_version: string,
     *     database_driver: string,
     *     database_ok: bool,
     *     database_error: string,
     *     release_version: string,
     *     migration_count: int,
     *     server_time: string
     * }
     */
    public function summary(): array
    {
        $databaseOk = false;
        $databaseError = '';
        try {
            $this->connection->fetchOne('SELECT 1');
            $databaseOk = true;
        } catch (\Throwable) {
            $databaseError = ErrorText::detail('ai_database_connect_failed');
        }
        $version = '';
        $migrationCount = 0;
        if ($databaseOk && $this->hasTable('sand_system_schema_migration')) {
            $count = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_schema_migration WHERE status = :status',
                ['status' => 'applied'],
            );
            $migrationCount = is_numeric($count) ? (int) $count : 0;
            $row = $this->connection->fetchAssociative(
                'SELECT release_version FROM sand_system_schema_migration WHERE status = :status ORDER BY id DESC LIMIT 1',
                ['status' => 'applied'],
            );
            if (is_array($row) && is_string($row['release_version'] ?? null)) {
                $version = $row['release_version'];
            }
        }

        return [
            'status' => $databaseOk ? 'healthy' : 'degraded',
            'php_version' => PHP_VERSION,
            'database_driver' => $this->connection->getDatabasePlatform()::class,
            'database_ok' => $databaseOk,
            'database_error' => $databaseError,
            'release_version' => $version,
            'migration_count' => $migrationCount,
            'server_time' => date(DATE_ATOM),
        ];
    }

    private function hasTable(string $table): bool
    {
        try {
            return $this->connection->createSchemaManager()->tablesExist([$table]);
        } catch (\Throwable) {
            return false;
        }
    }
}
