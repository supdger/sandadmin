<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;

/** 清空 SAND_MIGRATION_TEST_DB_URL 指向的预分配隔离库；空库不做任何写入。 */
final class MigrationDatabaseReset
{
    public static function run(string $url): void
    {
        $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            $isMysql = str_starts_with(strtolower($url), 'mysql');
            $tables = $connection->fetchFirstColumn($isMysql
                ? 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\''
                : 'SELECT tablename FROM pg_tables WHERE schemaname = \'public\'');
            if ($tables === []) {
                return;
            }
            if (!$isMysql) {
                $connection->executeStatement('DROP SCHEMA public CASCADE');
                $connection->executeStatement('CREATE SCHEMA public');

                return;
            }
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                if (is_string($table)) {
                    $connection->executeStatement('DROP TABLE IF EXISTS ' . $connection->quoteSingleIdentifier($table));
                }
            }
        } finally {
            $connection->close();
        }
    }
}
