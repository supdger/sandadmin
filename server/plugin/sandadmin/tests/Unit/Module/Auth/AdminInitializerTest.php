<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Auth\AdminInitializer;

final class AdminInitializerTest extends TestCase
{
    public function testRejectsShortInitialPassword(): void
    {
        $connection = $this->createStub(Connection::class);
        $initializer = new AdminInitializer($connection);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('至少 12 位');
        $initializer->initialize('adminuser', 'Abcdef12345', '13900001111');
    }

    public function testRejectsShortMultibytePasswordByCharCount(): void
    {
        $connection = $this->createStub(Connection::class);
        $initializer = new AdminInitializer($connection);

        // 4 个中文 + 4 个 ASCII = 16 字节但仅 8 个字符，必须按字符数拒绝
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('至少 12 位');
        $initializer->initialize('adminuser', '密码测试Ab12', '13900001111');
    }

    public function testAcceptsTwelveCharMultibytePassword(): void
    {
        $connection = $this->sqliteConnection();
        $initializer = new AdminInitializer($connection);

        $result = $initializer->initialize('adminuser', '安全管理口令测试Ab12', '13900001111', '总管');
        self::assertTrue($result['created']);
        self::assertGreaterThan(0, $result['user_id']);
    }

    public function testRejectsWeakInitialPassword(): void
    {
        $connection = $this->createStub(Connection::class);
        $initializer = new AdminInitializer($connection);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('管理员密码太常见');
        $initializer->initialize('adminuser', 'password1234', '13900001111');
    }

    public function testRejectsNumericUsernameDifferentFromPhone(): void
    {
        $connection = $this->createStub(Connection::class);
        $initializer = new AdminInitializer($connection);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('纯数字登录账号必须等于本人手机号');
        $initializer->initialize('13800001111', 'StrongPass9876', '13900001111');
    }

    public function testGeneratedPasswordIsLongAndMixed(): void
    {
        for ($index = 0; $index < 20; $index++) {
            $password = AdminInitializer::generatePassword();
            self::assertSame(20, strlen($password));
            self::assertMatchesRegularExpression('/[A-Za-z]/', $password);
            self::assertMatchesRegularExpression('/[0-9]/', $password);
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9]+\z/', $password);
        }
    }

    public function testInitializeCreatesSuperRoleBindingAndIsIdempotent(): void
    {
        $connection = $this->sqliteConnection();
        $initializer = new AdminInitializer($connection);
        $password = AdminInitializer::generatePassword();

        $first = $initializer->initialize('admin', $password, '13900001111', '总管');
        self::assertTrue($first['created']);
        self::assertGreaterThan(0, $first['user_id']);

        $roleCount = $connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role ur JOIN sand_system_role r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.is_super = 1',
            [$first['user_id']],
        );
        self::assertSame(1, is_numeric($roleCount) ? (int) $roleCount : 0);

        $connection->executeStatement(
            'UPDATE sand_system_installation SET setup_complete_time = \'2026-01-01 00:00:00\' WHERE id = 1',
        );

        $second = $initializer->initialize('otheradmin', AdminInitializer::generatePassword(), '13900002222', '另一个');
        self::assertFalse($second['created']);
        self::assertSame($first['user_id'], $second['user_id']);
        self::assertSame('admin', $second['existing_username']);
        self::assertSame(
            '2026-01-01 00:00:00',
            $connection->fetchOne('SELECT setup_complete_time FROM sand_system_installation WHERE id = 1'),
        );
    }

    public function testInitializeRejectsConflictWithNonSuperUser(): void
    {
        $connection = $this->sqliteConnection();
        $connection->executeStatement(
            'INSERT INTO sand_system_dept (id, parent_id, name, sort, status) VALUES (1, NULL, \'系统管理\', 0, 1)',
        );
        $connection->executeStatement(
            'INSERT INTO sand_system_user (username, phone, nickname, dept_id, password_hash, password_policy_tier, must_change_password, is_super, is_admin, status)'
            . ' VALUES (\'admin\', \'13900001111\', \'普通用户\', 1, \'hash\', \'normal\', 0, 0, 0, 1)',
        );

        $initializer = new AdminInitializer($connection);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('账号或手机号已存在');
        $initializer->initialize('admin', AdminInitializer::generatePassword(), '13900002222');
    }

    private function sqliteConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE sand_system_dept (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER NULL, name TEXT NOT NULL, sort INTEGER NOT NULL, status INTEGER NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, code TEXT NOT NULL, remark TEXT NULL, data_scope TEXT NOT NULL, is_system INTEGER NOT NULL, is_super INTEGER NOT NULL, status INTEGER NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NULL, phone TEXT NOT NULL, nickname TEXT NOT NULL, dept_id INTEGER NOT NULL, password_hash TEXT NOT NULL, password_policy_tier TEXT NOT NULL, must_change_password INTEGER NOT NULL, must_change_reason TEXT NULL, is_super INTEGER NOT NULL, is_admin INTEGER NOT NULL, status INTEGER NOT NULL, delete_time TEXT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_installation (id INTEGER PRIMARY KEY, host_version TEXT NOT NULL, setup_state TEXT NOT NULL, setup_complete_time TEXT NULL, update_time TEXT NULL)',
        );

        return $connection;
    }
}
