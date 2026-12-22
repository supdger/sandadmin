<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\RoleService;

/** 角色授权目录与兼容期存量权限：sqlite 内存库只验证服务逻辑，不替代双库集成测试。 */
final class RoleServicePermissionTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_role ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' name VARCHAR(20) NOT NULL,'
            . ' remark VARCHAR(100) NULL,'
            . ' is_system BOOLEAN NOT NULL DEFAULT 0,'
            . ' is_super BOOLEAN NOT NULL DEFAULT 0,'
            . ' status INTEGER NOT NULL DEFAULT 1,'
            . ' data_scope VARCHAR(32) NOT NULL DEFAULT \'self\','
            . ' authz_version INTEGER NOT NULL DEFAULT 1,'
            . ' update_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
        $this->connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code VARCHAR(128) NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id INTEGER NOT NULL, dept_id INTEGER NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY AUTOINCREMENT, delete_time DATETIME NULL, authz_version INTEGER NOT NULL DEFAULT 1, update_time DATETIME NULL)');
        $this->connection->executeStatement('CREATE TABLE sand_system_session (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, revoked_time DATETIME NULL, revoked_reason VARCHAR(32) NULL)');
        $this->connection->executeStatement(
            'CREATE TABLE sand_system_audit_log ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' actor_type VARCHAR(8) NOT NULL,'
            . ' actor_id INTEGER NULL,'
            . ' actor_name VARCHAR(20) NOT NULL,'
            . ' module VARCHAR(64) NOT NULL,'
            . ' action VARCHAR(96) NOT NULL,'
            . ' action_text VARCHAR(255) NOT NULL,'
            . ' target_type VARCHAR(64) NOT NULL,'
            . ' target_id VARCHAR(64) NOT NULL,'
            . ' target_label VARCHAR(128) NOT NULL,'
            . ' succeeded BOOLEAN NOT NULL,'
            . ' changes TEXT NULL,'
            . ' ip VARCHAR(64) NULL,'
            . ' location VARCHAR(64) NOT NULL,'
            . ' device_label VARCHAR(64) NOT NULL,'
            . ' request_id VARCHAR(64) NOT NULL,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testPermissionTreeHasNoHostAiEntries(): void
    {
        foreach ($this->service()->permissionTree()['items'] as $group) {
            self::assertNotSame('ai', $group['group_key']);
            self::assertNotSame('SandAI', $group['group_title']);
            $menus = $group['menus'] ?? null;
            self::assertIsArray($menus);
            foreach ($menus as $menu) {
                self::assertIsArray($menu);
                $menuKey = $menu['menu_key'] ?? null;
                self::assertIsString($menuKey);
                self::assertStringStartsNotWith('ai:', $menuKey);
                $actions = $menu['actions'] ?? null;
                self::assertIsArray($actions);
                foreach ($actions as $action) {
                    self::assertIsArray($action);
                    $code = $action['code'] ?? null;
                    self::assertIsString($code);
                    self::assertStringStartsNotWith('ai:', $code);
                }
            }
        }
    }

    public function testSavePermissionsKeepsLegacyPluginGrants(): void
    {
        $roleId = $this->addRole('兼容授权角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'ai:provider:index']);
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);

        $this->service()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $this->actor(), 'req-save-legacy-permissions', '127.0.0.1', 'phpunit');

        self::assertSame(
            ['ai:provider:index', 'sand_old:page:read', PermissionRegistry::USER_INDEX],
            $this->connection->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [$roleId],
            ),
        );
    }

    public function testSavePermissionsAcceptsAlreadyHeldLegacyGrantFromLegacyClient(): void
    {
        $roleId = $this->addRole('旧客户端角色');
        $this->connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);

        $this->service()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX, 'sand_old:page:read'],
            'base_version' => 1,
        ], $this->actor(), 'req-save-held-legacy', '127.0.0.1', 'phpunit');

        self::assertSame(
            ['sand_old:page:read', PermissionRegistry::USER_INDEX],
            $this->connection->fetchFirstColumn(
                'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
                [$roleId],
            ),
        );
    }

    public function testSavePermissionsRejectsUnknownLegacyGrantNotAlreadyHeld(): void
    {
        $roleId = $this->addRole('新增旧码角色');

        try {
            $this->service()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => ['sand_old:page:write'],
                'base_version' => 1,
            ], $this->actor(), 'req-save-unknown-legacy', '127.0.0.1', 'phpunit');
            self::fail('权限树外且角色原本没有的旧权限不能新增');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }
    }

    private function service(): RoleService
    {
        return new RoleService($this->connection, new OrgAudit($this->connection), new OrgIdempotency(null));
    }

    private function actor(): OrgActor
    {
        return new OrgActor(0, '测试账号', null, true, ['*']);
    }

    private function addRole(string $name): int
    {
        $this->connection->insert('sand_system_role', [
            'name' => $name,
            'data_scope' => 'self',
        ]);

        return (int) $this->connection->lastInsertId();
    }
}
