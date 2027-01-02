<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/** 插件账本相关表的 sqlite 版：单元测试用它执行真实 SQL；PostgreSQL/MySQL 由集成套件复跑。 */
final class PluginLedgerSchema
{
    public static function open(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE sand_system_plugin ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(64) NOT NULL,'
            . ' version VARCHAR(32) NOT NULL, host_constraint VARCHAR(32), manifest_sha256 VARCHAR(64),'
            . ' state VARCHAR(16) NOT NULL, resume_state VARCHAR(16), desired_state VARCHAR(16) NOT NULL DEFAULT \'disabled\','
            . ' state_version INTEGER NOT NULL DEFAULT 1, active_release_id VARCHAR(64), pending_release_id VARCHAR(64),'
            . ' package_sha256 VARCHAR(64), publisher_key_id VARCHAR(64), database_requirements TEXT,'
            . ' migration_namespace VARCHAR(64), last_request_id INTEGER, residue TEXT, last_error_code VARCHAR(64),'
            . ' install_time DATETIME, uninstall_time DATETIME, update_time DATETIME)',
            'CREATE TABLE sand_system_plugin_object ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, plugin_code VARCHAR(64) NOT NULL, connection_name VARCHAR(64) NOT NULL,'
            . ' database_identity VARCHAR(128) NOT NULL, schema_name VARCHAR(64) NOT NULL, object_type VARCHAR(24) NOT NULL,'
            . ' object_name VARCHAR(128) NOT NULL, migration_namespace VARCHAR(64) NOT NULL, migration_version VARCHAR(4) NOT NULL,'
            . ' definition_hash VARCHAR(64) NOT NULL, created_request_id INTEGER, ownership_state VARCHAR(16) NOT NULL,'
            . ' update_time DATETIME, UNIQUE(database_identity, schema_name, object_type, object_name))',
            'CREATE TABLE sand_system_schedule ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(128) NOT NULL, plugin_code VARCHAR(64),'
            . ' suspend_time DATETIME, update_time DATETIME)',
            'CREATE TABLE sand_system_plugin_extension ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT, plugin_code VARCHAR(64), suspend_time DATETIME, update_time DATETIME)',
        ] as $sql) {
            $connection->executeStatement($sql);
        }

        return $connection;
    }
}
