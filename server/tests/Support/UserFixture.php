<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;

/** 集成测试用户夹具：created_by/requested_by 外键必须指向真实用户。 */
final class UserFixture
{
    public static function ensureUser(Connection $connection, string $phone, string $nickname, string $deptName): int
    {
        $dialect = SqlDialect::fromConnection($connection);

        $deptId = self::id($connection->fetchOne(
            'SELECT id FROM sand_system_dept WHERE name = ?',
            [$deptName],
        ));
        if ($deptId === 0) {
            $row = $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_dept (name, status) VALUES (:name, 1)',
                ['name' => $deptName],
                'sand_system_dept',
                ['id'],
            );
            $deptId = self::id($row['id'] ?? null);
        }

        $userId = self::id($connection->fetchOne(
            'SELECT id FROM sand_system_user WHERE phone = ? AND delete_time IS NULL',
            [$phone],
        ));
        if ($userId === 0) {
            $row = $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_user (phone, nickname, password_hash, dept_id, status)'
                . ' VALUES (:phone, :nickname, :password_hash, :dept_id, 1)',
                [
                    'phone' => $phone,
                    'nickname' => $nickname,
                    'password_hash' => 'test-hash',
                    'dept_id' => $deptId,
                ],
                'sand_system_user',
                ['id'],
            );
            $userId = self::id($row['id'] ?? null);
        }

        return $userId;
    }

    private static function id(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
