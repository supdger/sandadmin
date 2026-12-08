<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Doctrine\DBAL\Connection;

/** 审计集成测试专用建表帮手；只服务测试库，不抢占正式迁移序号。 */
final class AuditSchema
{
    public static function reset(Connection $connection): void
    {
        self::drop($connection);
        $driver = $connection->getParams()['driver'] ?? '';
        if ($driver === 'pdo_pgsql') {
            self::createPostgresql($connection);
            return;
        }
        if ($driver === 'pdo_mysql') {
            self::createMysql($connection);
            return;
        }
        throw new \InvalidArgumentException('审计集成测试只支持 PostgreSQL/MySQL');
    }

    public static function drop(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS sand_system_audit_checkpoint');
        $connection->executeStatement('DROP TABLE IF EXISTS sand_system_audit_event');
        $connection->executeStatement('DROP TABLE IF EXISTS sand_system_audit_chain_head');
    }

    private static function createPostgresql(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_audit_event (
                id bigint NOT NULL PRIMARY KEY,
                chain_key varchar(64) NOT NULL,
                chain_seq bigint NOT NULL,
                event_kind varchar(32) NOT NULL,
                action varchar(96) NOT NULL,
                summary varchar(255) NOT NULL,
                actor_type varchar(16) NOT NULL,
                actor_id varchar(64) NULL,
                actor_name varchar(64) NOT NULL,
                org_id bigint NOT NULL,
                trace_id varchar(128) NOT NULL,
                ip inet NULL,
                resource_type varchar(64) NOT NULL,
                resource_id varchar(128) NOT NULL,
                resource_label varchar(128) NOT NULL,
                succeeded boolean NOT NULL,
                error_code varchar(64) NULL,
                changes jsonb NOT NULL,
                metadata jsonb NOT NULL,
                payload text NOT NULL,
                event_time timestamptz(6) NOT NULL,
                previous_hash char(64) NOT NULL,
                entry_hash char(64) NOT NULL,
                create_time timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT uk_sand_system_audit_event_chain_seq UNIQUE (chain_key, chain_seq)
            )
        SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_audit_chain_head (
                chain_key varchar(64) NOT NULL PRIMARY KEY,
                head_seq bigint NOT NULL,
                head_hash char(64) NOT NULL,
                create_time timestamptz(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
                update_time timestamptz(6) NULL
            )
        SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_audit_checkpoint (
                chain_key varchar(64) NOT NULL PRIMARY KEY,
                chain_seq bigint NOT NULL,
                chain_hash char(64) NOT NULL,
                verify_time timestamptz(6) NOT NULL
            )
        SQL);
    }

    private static function createMysql(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_audit_event (
                id bigint NOT NULL PRIMARY KEY,
                chain_key varchar(64) NOT NULL,
                chain_seq bigint NOT NULL,
                event_kind varchar(32) NOT NULL,
                action varchar(96) NOT NULL,
                summary varchar(255) NOT NULL,
                actor_type varchar(16) NOT NULL,
                actor_id varchar(64) NULL,
                actor_name varchar(64) NOT NULL,
                org_id bigint NOT NULL,
                trace_id varchar(128) NOT NULL,
                ip varchar(45) NULL,
                resource_type varchar(64) NOT NULL,
                resource_id varchar(128) NOT NULL,
                resource_label varchar(128) NOT NULL,
                succeeded boolean NOT NULL,
                error_code varchar(64) NULL,
                changes json NOT NULL,
                metadata json NOT NULL,
                payload mediumtext NOT NULL,
                event_time datetime(6) NOT NULL,
                previous_hash char(64) NOT NULL,
                entry_hash char(64) NOT NULL,
                create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                CONSTRAINT uk_sand_system_audit_event_chain_seq UNIQUE (chain_key, chain_seq)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
        SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_audit_chain_head (
                chain_key varchar(64) NOT NULL PRIMARY KEY,
                head_seq bigint NOT NULL,
                head_hash char(64) NOT NULL,
                create_time datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                update_time datetime(6) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
        SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE sand_system_audit_checkpoint (
                chain_key varchar(64) NOT NULL PRIMARY KEY,
                chain_seq bigint NOT NULL,
                chain_hash char(64) NOT NULL,
                verify_time datetime(6) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
        SQL);
    }
}
