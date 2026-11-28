<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;

/** 集成测试用户夹具：created_by/requested_by 外键必须指向真实用户。 */
final class UserFixture
{
    public static function ensureUser(Connection $connection, string $phone, string $nickname, string $deptName): int
    {
        $deptId = self::id($connection->fetchOne(
            'SELECT id FROM sand_system_dept WHERE name = ?',
            [$deptName],
        ));
        if ($deptId === 0) {
            $deptId = self::id($connection->fetchOne(
                'INSERT INTO sand_system_dept (name, status) VALUES (:name, 1) RETURNING id',
                ['name' => $deptName],
            ));
        }

        $userId = self::id($connection->fetchOne(
            'SELECT id FROM sand_system_user WHERE phone = ? AND delete_time IS NULL',
            [$phone],
        ));
        if ($userId === 0) {
            $userId = self::id($connection->fetchOne(
                'INSERT INTO sand_system_user (phone, nickname, password_hash, dept_id, status)'
                . ' VALUES (:phone, :nickname, :password_hash, :dept_id, 1) RETURNING id',
                [
                    'phone' => $phone,
                    'nickname' => $nickname,
                    'password_hash' => 'test-hash',
                    'dept_id' => $deptId,
                ],
            ));
        }

        return $userId;
    }

    private static function id(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
