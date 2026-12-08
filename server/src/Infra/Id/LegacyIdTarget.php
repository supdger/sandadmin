<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Doctrine\DBAL\Connection;

/** 存量切换证据绑定的物理目标摘要；摘要不包含口令、用户名或连接串。 */
final class LegacyIdTarget
{
    public static function digest(Connection $connection): string
    {
        $driver = $connection->getParams()['driver'] ?? '';
        if (str_contains(strtolower($driver), 'mysql')) {
            $row = $connection->fetchAssociative('SELECT @@server_uuid AS server_id, DATABASE() AS database_name');
            if (!is_array($row)) {
                throw new SnowflakeConfigException('无法读取 MySQL 物理目标身份');
            }

            return self::digestParts('mysql', $row['server_id'] ?? null, $row['database_name'] ?? null, null);
        }

        $row = $connection->fetchAssociative(
            'SELECT system_identifier::text AS server_id, current_database() AS database_name, current_schema() AS schema_name,'
            . ' pg_is_in_recovery() AS in_recovery FROM pg_control_system()',
        );
        if (!is_array($row)) {
            throw new SnowflakeConfigException('无法读取 PostgreSQL 物理目标身份');
        }

        return self::digestParts('postgres', $row['server_id'] ?? null, $row['database_name'] ?? null, $row['schema_name'] ?? null, $row['in_recovery'] ?? null);
    }

    public static function digestPdo(\PDO $pdo): string
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $statement = $pdo->query('SELECT @@server_uuid AS server_id, DATABASE() AS database_name');
            $row = $statement instanceof \PDOStatement ? $statement->fetch(\PDO::FETCH_ASSOC) : false;
            if (!is_array($row)) {
                throw new SnowflakeConfigException('无法读取 MySQL 物理目标身份');
            }

            return self::digestParts('mysql', $row['server_id'] ?? null, $row['database_name'] ?? null, null);
        }
        if ($driver === 'pgsql') {
            $statement = $pdo->query(
                'SELECT system_identifier::text AS server_id, current_database() AS database_name, current_schema() AS schema_name,'
                . ' pg_is_in_recovery() AS in_recovery FROM pg_control_system()'
            );
            $row = $statement instanceof \PDOStatement ? $statement->fetch(\PDO::FETCH_ASSOC) : false;
            if (!is_array($row)) {
                throw new SnowflakeConfigException('无法读取 PostgreSQL 物理目标身份');
            }

            return self::digestParts('postgres', $row['server_id'] ?? null, $row['database_name'] ?? null, $row['schema_name'] ?? null, $row['in_recovery'] ?? null);
        }

        throw new SnowflakeConfigException('存量编号切换只支持 PostgreSQL 或 MySQL 目标');
    }

    private static function digestParts(string $driver, mixed $serverId, mixed $database, mixed $schema, mixed $inRecovery = null): string
    {
        foreach (['server_id' => $serverId, 'database' => $database] as $field => $value) {
            if (!is_string($value) || $value === '') {
                throw new SnowflakeConfigException('物理目标身份缺少 ' . $field);
            }
        }
        if ($driver === 'postgres' && $schema !== 'public') {
            throw new SnowflakeConfigException('PostgreSQL 存量切换目标必须固定 public schema');
        }

        /** @var string $serverText */
        $serverText = $serverId;
        /** @var string $databaseText */
        $databaseText = $database;
        $schemaText = is_string($schema) ? $schema : '';
        // PostgreSQL 物理复制共用 system_identifier；把写入身份纳入摘要，
        // 防止证据在只读副本上被误认为同一写目标。晋升 failover 会改变摘要并按运维边界重新签核。
        $role = '';
        if ($driver === 'postgres') {
            if (!in_array($inRecovery, [true, false, 't', 'f', 1, 0, '1', '0'], true)) {
                throw new SnowflakeConfigException('物理目标身份缺少写库状态');
            }
            $role = in_array($inRecovery, [true, 't', 1, '1'], true) ? 'replica' : 'primary';
        }

        return 'sha256:' . hash('sha256', implode('|', [$driver, $serverText, $databaseText, $schemaText, $role]));
    }
}
