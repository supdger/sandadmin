<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai\Tool;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 系统健康只读工具；只查版本、数据库连通与迁移账本，不触碰写操作。 */
final readonly class SystemHealthTool implements AiToolHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function handle(AiToolContext $context, array $arguments): array
    {
        $databaseOk = false;
        $databaseError = '';
        try {
            $this->connection->fetchOne('SELECT 1');
            $databaseOk = true;
        } catch (\Throwable $error) {
            $databaseError = ErrorText::detail('ai_database_connect_failed');
        }
        $version = null;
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
            if (is_array($row)) {
                $value = $row['release_version'] ?? null;
                $version = is_string($value) ? $value : null;
            }
        }

        return [
            'status' => $databaseOk ? 'healthy' : 'degraded',
            'php_version' => PHP_VERSION,
            'database_driver' => $this->connection->getDatabasePlatform()::class,
            'database_ok' => $databaseOk,
            'database_error' => $databaseError,
            'release_version' => $version ?? '',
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
