<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 生产迁移连接提供者：把 URL 解析成 DBAL 参数并建立非持久连接。
 * 交付前先确认物理会话稳定、写主身份可证；MySQL 迁移会话显式开独立提交、严格模式与约束检查。
 */
final class DbalMigrationConnectionProvider implements MigrationConnectionProvider
{
    public function connect(string $dsn): Connection
    {
        $params = DatabaseUrlParser::parse($dsn);
        $driverOptions = $params['driverOptions'] ?? [];
        $driverOptions[\PDO::ATTR_PERSISTENT] = false;
        $params['driverOptions'] = $driverOptions;
        $conn = DriverManager::getConnection($params);

        try {
            $dialect = MigrationDialect::fromConnection($conn);
            if ($dialect === MigrationDialect::Mysql) {
                $conn->executeStatement('SET SESSION autocommit = 1');
                $conn->executeStatement("SET SESSION sql_mode = '" . MigrationDialect::mysqlRequiredSqlMode() . "'");
                $conn->executeStatement('SET SESSION foreign_key_checks = 1');
                $conn->executeStatement('SET SESSION unique_checks = 1');
            }
            $before = MigrationLock::physicalSessionId($conn, $dialect);
            MigrationDownPolicy::probeTarget($conn, $dialect);
            $after = MigrationLock::physicalSessionId($conn, $dialect);
            if ($before !== $after) {
                throw new MigrationException('迁移连接物理会话在交付前换代，拒绝使用');
            }

            return $conn;
        } catch (\Throwable $error) {
            try {
                $conn->close();
            } catch (\Throwable) {
                // 连接交付失败时，关闭失败不能掩盖原始拒绝原因
            }
            throw $error;
        }
    }
}
