<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\App\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\AdminInitializer;

/** 初始管理员写入的真实双库回归；sand:install 与 sand:init-admin 统一经 AdminInitializer 执行。 */
final class InstallAdminTest extends TestCase
{
    public function testCreateIsIdempotentBindsSuperRoleAndPreservesFirstCompletionTime(): void
    {
        $connection = $this->connect();
        if (!$connection instanceof Connection) {
            self::fail('需要 SAND_TEST_DB_URL 指向已应用迁移的 PostgreSQL 或 MySQL');
        }
        try {
            $connection->fetchOne('SELECT 1 FROM sand_system_user LIMIT 1');
            $connection->fetchOne('SELECT 1 FROM sand_system_installation LIMIT 1');
        } catch (\Throwable) {
            self::fail('测试库尚未应用宿主迁移');
        }

        $suffix = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $phone = '139' . $suffix;
        $username = 'it' . bin2hex(random_bytes(5));
        $password = 'It' . bin2hex(random_bytes(8)) . '9';

        $initializer = new AdminInitializer($connection);
        $first = $initializer->initialize($username, $password, $phone, '安装测试');
        $userId = $first['user_id'];
        self::assertIsInt($userId);
        self::assertGreaterThan(0, $userId);
        if ($first['created']) {
            $firstHash = $connection->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$userId]);
            self::assertIsString($firstHash);
            self::assertTrue(password_verify($password, $firstHash));

            $roleBound = $connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_user_role ur JOIN sand_system_role r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.is_super',
                [$userId],
            );
            self::assertSame(1, is_numeric($roleBound) ? (int) $roleBound : 0);
        }

        $firstCompletedAt = $connection->fetchOne('SELECT setup_complete_time FROM sand_system_installation WHERE id = 1');
        self::assertNotEmpty($firstCompletedAt);

        $second = $initializer->initialize($username, 'ChangedStrongPass99', $phone, '安装测试');
        self::assertFalse($second['created']);
        self::assertSame($userId, $second['user_id']);

        $state = $connection->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1');
        self::assertSame('completed', $state);
        self::assertSame(
            $firstCompletedAt,
            $connection->fetchOne('SELECT setup_complete_time FROM sand_system_installation WHERE id = 1'),
        );
    }

    private function connect(): ?Connection
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return null;
        }
        try {
            return DriverManager::getConnection(DatabaseUrlParser::parse($url));
        } catch (\Throwable) {
            return null;
        }
    }
}
