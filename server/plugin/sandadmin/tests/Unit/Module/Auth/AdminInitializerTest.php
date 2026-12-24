<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;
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
        self::assertSame(
            ['超级管理员', '普通管理员', '只读审计员'],
            $connection->fetchFirstColumn('SELECT name FROM sand_system_role ORDER BY id'),
        );
        self::assertSame(38, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_role_permission'));
        $auditorCodes = $connection->fetchFirstColumn(
            'SELECT rp.permission_code FROM sand_system_role_permission rp'
            . ' JOIN sand_system_role r ON r.id = rp.role_id'
            . ' WHERE r.code = \'audit_readonly\' ORDER BY rp.permission_code',
        );
        self::assertContains(PermissionRegistry::LOGIN_LOG_INDEX, $auditorCodes);
        self::assertContains(PermissionRegistry::AUDIT_LOG_INDEX, $auditorCodes);
        self::assertSame(4, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_type'));
        self::assertSame(12, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item'));
        self::assertSame(4, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_setting'));
        self::assertSame(
            ['site.description', 'site.locale', 'site.name', 'site.timezone'],
            $connection->fetchFirstColumn('SELECT "key" FROM sand_system_setting ORDER BY "key"'),
        );
        $siteNameJson = $connection->fetchOne("SELECT \"value\" FROM sand_system_setting WHERE \"key\" = 'site.name'");
        self::assertIsString($siteNameJson);
        self::assertSame(
            'SandAdmin 管理后台',
            json_decode($siteNameJson, true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            ['正常', '停用', '未知', '男', '女', '是', '否', '登录日志', '操作日志', '审计日志', '安全日志', '系统日志'],
            $connection->fetchFirstColumn('SELECT label FROM sand_system_dict_item ORDER BY id'),
        );

        $connection->executeStatement(
            'UPDATE sand_system_installation SET setup_complete_time = \'2026-01-01 00:00:00\' WHERE id = 1',
        );
        $connection->executeStatement('UPDATE sand_system_dept SET name = \'总部\'');

        $second = $initializer->initialize('otheradmin', AdminInitializer::generatePassword(), '13900002222', '另一个');
        self::assertFalse($second['created']);
        self::assertSame($first['user_id'], $second['user_id']);
        self::assertSame('admin', $second['existing_username']);
        self::assertSame(
            '2026-01-01 00:00:00',
            $connection->fetchOne('SELECT setup_complete_time FROM sand_system_installation WHERE id = 1'),
        );
        self::assertSame(3, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_role'));
        self::assertSame(38, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_role_permission'));
        self::assertSame(4, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_type'));
        self::assertSame(12, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item'));
        self::assertSame(4, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_setting'));
        self::assertSame(1, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dept'));
        self::assertSame('总部', $connection->fetchOne('SELECT name FROM sand_system_dept'));
    }

    public function testExistingAuditorRoleBackfillsLogReadPermissionsWithoutDuplicating(): void
    {
        $connection = $this->sqliteConnection();
        $connection->executeStatement(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (\'旧只读审计员\', \'audit_readonly\', \'存量实例\', \'all\', 1, 0, 1)',
        );
        $initializer = new AdminInitializer($connection);

        $first = $initializer->initialize('admin', AdminInitializer::generatePassword(), '13900001111', '总管');
        self::assertTrue($first['created']);
        $codes = static fn (): array => $connection->fetchFirstColumn(
            'SELECT rp.permission_code FROM sand_system_role_permission rp'
            . ' JOIN sand_system_role r ON r.id = rp.role_id'
            . ' WHERE r.code = \'audit_readonly\' ORDER BY rp.permission_code',
        );
        self::assertContains(PermissionRegistry::LOGIN_LOG_INDEX, $codes());
        self::assertContains(PermissionRegistry::AUDIT_LOG_INDEX, $codes());
        $count = $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_role_permission');

        $second = $initializer->initialize('otheradmin', AdminInitializer::generatePassword(), '13900002222');
        self::assertFalse($second['created']);
        self::assertSame($count, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_role_permission'));
    }

    public function testAuditorPermissionReconciliationIsIdempotentAndPreservesHistory(): void
    {
        $connection = $this->sqliteConnection();
        $connection->executeStatement(
            "INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)"
            . " VALUES ('只读审计员', 'audit_readonly', '存量实例', 'all', 1, 0, 1)",
        );
        $roleId = $connection->fetchOne("SELECT id FROM sand_system_role WHERE code = 'audit_readonly'");
        self::assertIsNumeric($roleId);
        $connection->insert('sand_system_role_permission', [
            'role_id' => (int) $roleId,
            'permission_code' => 'system:user:index',
        ]);

        $initializer = new AdminInitializer($connection);
        $initializer->reconcileAuditorPermissions();
        $initializer->reconcileAuditorPermissions();

        self::assertSame(
            ['system:audit-log:index', 'system:login-log:index', 'system:user:index'],
            $connection->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [(int) $roleId],
            ),
        );
    }

    public function testExistingChineseNamedCustomDictTypeIsNotUsedForSystemSeeds(): void
    {
        $connection = $this->sqliteConnection();
        $connection->executeStatement(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (\'普通管理员\', \'role_custom\', \'旧角色\', \'all\', 0, 0, 1)',
        );
        $connection->executeStatement(
            'INSERT INTO sand_system_dict_type (code, name, remark, is_system)'
            . ' VALUES (\'dict_custom\', \'状态\', \'旧选项组\', 0)',
        );
        $customTypeId = $connection->fetchOne("SELECT id FROM sand_system_dict_type WHERE code = 'dict_custom'");
        self::assertIsNumeric($customTypeId);
        $customTypeId = (int) $customTypeId;
        $connection->executeStatement(
            'INSERT INTO sand_system_dict_item (type_id, label, value, color, is_default, is_system, status, sort)'
            . ' VALUES (?, \'既有启用\', \'custom_enabled\', NULL, 1, 0, 1, 9)',
            [$customTypeId],
        );

        $initializer = new AdminInitializer($connection);
        $result = $initializer->initialize('admin', AdminInitializer::generatePassword(), '13900001111', '总管');

        self::assertTrue($result['created']);
        self::assertSame(3, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_role'));
        self::assertSame(1, $this->countRows($connection, "SELECT COUNT(*) FROM sand_system_role WHERE name = '普通管理员'"));
        self::assertSame(4, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_type'));
        self::assertSame(0, $this->countRows($connection, "SELECT COUNT(*) FROM sand_system_dict_type WHERE code = 'system_status'"));
        self::assertSame(1, $this->countRows($connection, "SELECT COUNT(*) FROM sand_system_dict_type WHERE name = '状态' AND code = 'dict_custom'"));
        self::assertSame(11, $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item'));
        self::assertSame(
            1,
            $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ?', [$customTypeId]),
        );
        self::assertSame(
            ['既有启用'],
            $connection->fetchFirstColumn('SELECT label FROM sand_system_dict_item WHERE type_id = ?', [$customTypeId]),
        );
        self::assertSame(
            1,
            $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$customTypeId]),
        );
    }

    public function testExistingDefaultInSystemDictTypeIsPreserved(): void
    {
        $connection = $this->sqliteConnection();
        $connection->executeStatement(
            'INSERT INTO sand_system_dict_type (code, name, remark, is_system)'
            . ' VALUES (\'system_status\', \'状态\', \'系统选项组\', 1)',
        );
        $typeId = $connection->fetchOne("SELECT id FROM sand_system_dict_type WHERE code = 'system_status'");
        self::assertIsNumeric($typeId);
        $typeId = (int) $typeId;
        $connection->executeStatement(
            'INSERT INTO sand_system_dict_item (type_id, label, value, color, is_default, is_system, status, sort)'
            . ' VALUES (?, \'既有默认\', \'custom_default\', NULL, 1, 0, 1, 9)',
            [$typeId],
        );

        $initializer = new AdminInitializer($connection);
        $result = $initializer->initialize('admin', AdminInitializer::generatePassword(), '13900001111', '总管');

        self::assertTrue($result['created']);
        self::assertSame(
            1,
            $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$typeId]),
        );
        self::assertSame(
            '既有默认',
            $connection->fetchOne('SELECT label FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$typeId]),
        );
        $seedDefault = $connection->fetchOne(
            'SELECT is_default FROM sand_system_dict_item WHERE type_id = ? AND value = \'1\'',
            [$typeId],
        );
        self::assertSame(0, is_numeric($seedDefault) ? (int) $seedDefault : 1);
    }

    public function testCustomDictTypeWithSystemCodeIsNotSeeded(): void
    {
        $connection = $this->sqliteConnection();
        $connection->executeStatement(
            'INSERT INTO sand_system_dict_type (code, name, remark, is_system)'
            . ' VALUES (\'system_gender\', \'自定义性别\', \'用户自建\', 0)',
        );
        $typeId = $connection->fetchOne("SELECT id FROM sand_system_dict_type WHERE code = 'system_gender'");
        self::assertIsNumeric($typeId);
        $typeId = (int) $typeId;

        $initializer = new AdminInitializer($connection);
        $result = $initializer->initialize('admin', AdminInitializer::generatePassword(), '13900001111', '总管');

        self::assertTrue($result['created']);
        self::assertSame(
            0,
            $this->countRows($connection, 'SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ?', [$typeId]),
        );
        self::assertSame(
            0,
            $this->countRows($connection, "SELECT COUNT(*) FROM sand_system_dict_type WHERE code = 'system_gender' AND is_system"),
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

    /** @param list<int> $params */
    private function countRows(Connection $connection, string $sql, array $params = []): int
    {
        $count = $connection->fetchOne($sql, $params);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function sqliteConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE sand_system_dept (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER NULL, name TEXT NOT NULL, sort INTEGER NOT NULL, status INTEGER NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, code TEXT NOT NULL, remark TEXT NULL, data_scope TEXT NOT NULL, is_system INTEGER NOT NULL, is_super INTEGER NOT NULL, status INTEGER NOT NULL, UNIQUE (name), UNIQUE (code))',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NULL, phone TEXT NOT NULL, nickname TEXT NOT NULL, dept_id INTEGER NOT NULL, password_hash TEXT NOT NULL, password_policy_tier TEXT NOT NULL, must_change_password INTEGER NOT NULL, must_change_reason TEXT NULL, is_super INTEGER NOT NULL, is_admin INTEGER NOT NULL, status INTEGER NOT NULL, delete_time TEXT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code TEXT NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_setting ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL, group_code TEXT NOT NULL)',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_dict_type (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL, name TEXT NOT NULL, remark TEXT NULL, is_system INTEGER NOT NULL, extension_key TEXT NULL, UNIQUE (code), UNIQUE (name))',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_dict_item (id INTEGER PRIMARY KEY AUTOINCREMENT, type_id INTEGER NOT NULL, label TEXT NOT NULL, value TEXT NOT NULL, color TEXT NULL, is_default INTEGER NOT NULL, is_system INTEGER NOT NULL, status INTEGER NOT NULL, sort INTEGER NOT NULL, UNIQUE (type_id, label), UNIQUE (type_id, value))',
        );
        $connection->executeStatement(
            'CREATE UNIQUE INDEX uk_sand_system_dict_item_default ON sand_system_dict_item (type_id) WHERE is_default = 1',
        );
        $connection->executeStatement(
            'CREATE TABLE sand_system_installation (id INTEGER PRIMARY KEY, host_version TEXT NOT NULL, setup_state TEXT NOT NULL, setup_complete_time TEXT NULL, update_time TEXT NULL)',
        );

        return $connection;
    }
}
