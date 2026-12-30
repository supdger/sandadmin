<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/** 组织写入口共用排他锁，先把跨用户、部门、角色的写入串起来。 */
final class OrgWriteLock
{
    public static function acquire(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $forUpdate = $platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
        $connection->fetchAllAssociative(
            'SELECT id FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL ORDER BY id' . $forUpdate,
        );
    }
}
