<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;

/** DBAL 统一入口：webman 进程内经 ProcessDatabase 复用同一物理连接。 */
final class DbalConnection
{
    /** @param array<array-key, mixed> $databaseConfig config('database.connections.pgsql') */
    public static function connection(array $databaseConfig): Connection
    {
        return ProcessDatabase::fromConfig($databaseConfig)->dbal();
    }
}
