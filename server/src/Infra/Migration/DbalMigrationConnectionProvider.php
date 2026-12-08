<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;

/**
 * 生产迁移连接提供者：把 URL 解析成 DBAL 参数并建立非持久连接。
 */
final class DbalMigrationConnectionProvider implements MigrationConnectionProvider
{
    public function connect(string $dsn): Connection
    {
        $params = DatabaseUrlParser::parse($dsn);
        $driverOptions = $params['driverOptions'] ?? [];
        $driverOptions[\PDO::ATTR_PERSISTENT] = false;
        $params['driverOptions'] = $driverOptions;

        return DriverManager::getConnection($params);
    }
}
