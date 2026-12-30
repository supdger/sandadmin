<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Setup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\AdminInitializer;

/** 初始管理员真实双库写入：网页安装与命令行安装统一复用内核 AdminInitializer。 */
final class InitialAdminIntegrationTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移测试库');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->conn->executeStatement('DELETE FROM sand_system_lifecycle_request');
        $this->conn->executeStatement('DELETE FROM sand_system_task_run');
        $this->conn->executeStatement('DELETE FROM sand_system_role_dept');
        $this->conn->executeStatement('DELETE FROM sand_system_role_permission');
        $this->conn->executeStatement('DELETE FROM sand_system_user_role');
        $this->conn->executeStatement('UPDATE sand_system_dept SET parent_id = NULL, leader_id = NULL');
        $this->conn->executeStatement('DELETE FROM sand_system_installation');
        $this->conn->executeStatement('DELETE FROM sand_system_user');
        $this->conn->executeStatement('DELETE FROM sand_system_role');
        $this->conn->executeStatement('DELETE FROM sand_system_dept');
        $this->conn->executeStatement('DELETE FROM sand_system_dict_item_ref');
        $this->conn->executeStatement('DELETE FROM sand_system_dict_item');
        $this->conn->executeStatement('DELETE FROM sand_system_dict_type');
        $keyColumn = $this->conn->getDatabasePlatform() instanceof AbstractMySQLPlatform ? '`key`' : '"key"';
        $this->conn->executeStatement(
            'DELETE FROM sand_system_setting WHERE ' . $keyColumn . " IN ('site.name', 'site.description', 'site.locale', 'site.timezone')",
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->close();
        }
    }

    public function testCreatesAdminOnceBindsSuperRoleAndMarksInstallationComplete(): void
    {
        $initializer = new AdminInitializer($this->conn);
        $password = 'Aa1' . bin2hex(random_bytes(6));

        $created = $initializer->initialize('admin', $password, '13900001111', '管理员');
        self::assertTrue($created['created']);
        self::assertIsInt($created['user_id']);
        self::assertGreaterThan(0, $created['user_id']);

        $hash = $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$created['user_id']]);
        self::assertIsString($hash);
        self::assertTrue(password_verify($password, $hash));
        self::assertSame('completed', $this->conn->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1'));
        self::assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM sand_system_user_role ur JOIN sand_system_role r ON r.id = ur.role_id WHERE r.is_super'),
        );
        self::assertSame(
            ['超级管理员', '普通管理员', '只读审计员'],
            $this->conn->fetchFirstColumn('SELECT name FROM sand_system_role ORDER BY id'),
        );
        self::assertSame(36, $this->countRows('SELECT COUNT(*) FROM sand_system_role_permission'));
        self::assertSame(4, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_type'));
        self::assertSame(
            ['system_boolean', 'system_gender', 'system_log_type', 'system_status'],
            $this->conn->fetchFirstColumn('SELECT code FROM sand_system_dict_type ORDER BY code'),
        );
        self::assertSame(12, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item'));
        self::assertSame(12, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE is_system'));
        self::assertSame(4, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE is_default'));
        self::assertSame(4, $this->countSeedSettings());

        $repeated = $initializer->initialize('admin', 'Bb2' . bin2hex(random_bytes(6)), '13900001111', '管理员');
        self::assertFalse($repeated['created']);
        self::assertSame($created['user_id'], $repeated['user_id']);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_user'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_dept'));
        self::assertSame(3, $this->countRows('SELECT COUNT(*) FROM sand_system_role'));
        self::assertSame(36, $this->countRows('SELECT COUNT(*) FROM sand_system_role_permission'));
        self::assertSame(4, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_type'));
        self::assertSame(12, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item'));
        self::assertSame(12, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE is_system'));
        self::assertSame(4, $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE is_default'));
        self::assertSame(4, $this->countSeedSettings());
    }

    public function testExistingCustomDictionaryAndRoleGrantsArePreservedOnRepeatInitialize(): void
    {
        $this->conn->executeStatement(
            'INSERT INTO sand_system_dict_type (code, name, remark, is_system)'
            . ' VALUES (\'dict_custom\', \'状态\', \'用户自建\', false)',
        );
        $customTypeId = $this->conn->fetchOne("SELECT id FROM sand_system_dict_type WHERE code = 'dict_custom'");
        self::assertIsNumeric($customTypeId);
        $customTypeId = (int) $customTypeId;
        $this->conn->executeStatement(
            'INSERT INTO sand_system_dict_item (type_id, label, value, color, is_default, is_system, status, sort)'
            . ' VALUES (:type_id, \'既有启用\', \'custom_enabled\', \'#123456\', true, false, 1, 9)',
            ['type_id' => $customTypeId],
        );
        $customItemBefore = $this->conn->fetchAssociative(
            'SELECT label, value, color, sort FROM sand_system_dict_item WHERE type_id = ?',
            [$customTypeId],
        );
        self::assertIsArray($customItemBefore);

        $this->conn->executeStatement(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (\'普通管理员\', \'role_custom\', \'用户自建角色\', \'all\', false, false, 1)',
        );
        $customRoleId = $this->conn->fetchOne("SELECT id FROM sand_system_role WHERE code = 'role_custom'");
        self::assertIsNumeric($customRoleId);
        $customRoleId = (int) $customRoleId;
        $this->conn->executeStatement(
            'INSERT INTO sand_system_role_permission (role_id, permission_code) VALUES (?, \'system:dept:index\')',
            [$customRoleId],
        );
        $grantsBefore = $this->conn->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$customRoleId],
        );

        $this->conn->executeStatement(
            'INSERT INTO sand_system_dict_type (code, name, remark, is_system)'
            . ' VALUES (\'system_boolean\', \'布尔\', \'系统选项组\', true)',
        );
        $systemTypeId = $this->conn->fetchOne("SELECT id FROM sand_system_dict_type WHERE code = 'system_boolean'");
        self::assertIsNumeric($systemTypeId);
        $systemTypeId = (int) $systemTypeId;
        $this->conn->executeStatement(
            'INSERT INTO sand_system_dict_item (type_id, label, value, color, is_default, is_system, status, sort)'
            . ' VALUES (:type_id, \'既存是\', \'custom_yes\', NULL, true, false, 1, 8)',
            ['type_id' => $systemTypeId],
        );
        $systemDefaultBefore = $this->conn->fetchAssociative(
            'SELECT label, value, color, sort FROM sand_system_dict_item WHERE type_id = ? AND is_default',
            [$systemTypeId],
        );
        self::assertIsArray($systemDefaultBefore);

        $initializer = new AdminInitializer($this->conn);
        $created = $initializer->initialize('admin', 'Aa1' . bin2hex(random_bytes(6)), '13900001111', '管理员');
        self::assertTrue($created['created']);

        self::assertSame(
            $customItemBefore,
            $this->conn->fetchAssociative('SELECT label, value, color, sort FROM sand_system_dict_item WHERE type_id = ?', [$customTypeId]),
        );
        self::assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ?', [$customTypeId]),
        );
        self::assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$customTypeId]),
        );
        self::assertSame(
            0,
            $this->countRows("SELECT COUNT(*) FROM sand_system_dict_type WHERE code = 'system_status'"),
        );
        self::assertSame(
            $systemDefaultBefore,
            $this->conn->fetchAssociative('SELECT label, value, color, sort FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$systemTypeId]),
        );
        self::assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$systemTypeId]),
        );
        self::assertSame(
            $grantsBefore,
            $this->conn->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [$customRoleId],
            ),
        );

        $repeated = $initializer->initialize('otheradmin', 'Bb2' . bin2hex(random_bytes(6)), '13900002222', '另一个');
        self::assertFalse($repeated['created']);
        self::assertSame(
            $customItemBefore,
            $this->conn->fetchAssociative('SELECT label, value, color, sort FROM sand_system_dict_item WHERE type_id = ?', [$customTypeId]),
        );
        self::assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$customTypeId]),
        );
        self::assertSame(
            $systemDefaultBefore,
            $this->conn->fetchAssociative('SELECT label, value, color, sort FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$systemTypeId]),
        );
        self::assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM sand_system_dict_item WHERE type_id = ? AND is_default', [$systemTypeId]),
        );
        self::assertSame(
            $grantsBefore,
            $this->conn->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [$customRoleId],
            ),
        );
    }

    public function testWeakPasswordIsRejectedBeforeAnyWrite(): void
    {
        $initializer = new AdminInitializer($this->conn);
        try {
            $initializer->initialize('admin', 'password1234', '13900001111', '管理员');
            self::fail('弱密码必须被拒绝');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_user'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_dept'));
    }

    private function countSeedSettings(): int
    {
        $keyColumn = $this->conn->getDatabasePlatform() instanceof AbstractMySQLPlatform ? '`key`' : '"key"';

        return $this->countRows(
            'SELECT COUNT(*) FROM sand_system_setting WHERE ' . $keyColumn . " IN ('site.name', 'site.description', 'site.locale', 'site.timezone')",
        );
    }

    /** @param list<int> $params */
    private function countRows(string $sql, array $params = []): int
    {
        $count = $this->conn->fetchOne($sql, $params);
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
