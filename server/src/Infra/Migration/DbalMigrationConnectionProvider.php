<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\ProcessDatabase;

/**
 * 生产迁移连接提供者：经统一传输、启动核验与迁移会话参数建立短生命周期连接。
 */
final class DbalMigrationConnectionProvider implements MigrationConnectionProvider
{
    /** @var array<int, ProcessDatabase> */
    private array $sessions = [];

    public function connect(string $dsn): Connection
    {
        $database = new ProcessDatabase(
            ['url' => $dsn, 'connect_timeout' => 5],
            DatabaseSession::PURPOSE_MIGRATION,
        );
        $connection = $database->dbal();
        $this->sessions[spl_object_id($connection)] = $database;

        return $connection;
    }

    /** 关闭本提供者发出的迁移会话；重复 close 按已关闭处理。 */
    public function closeConnection(Connection $connection): void
    {
        $id = spl_object_id($connection);
        $database = $this->sessions[$id] ?? null;
        unset($this->sessions[$id]);
        $database?->close();
        $connection->close();
    }
}
