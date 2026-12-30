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
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Support\OrderProbeConnection;

/** 用户写权限边界、超管保留和高危二次确认的服务级回归。 */
final class UserWriteGuardTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'serverVersion' => '17', 'wrapperClass' => OrderProbeConnection::class]);
        $this->createSchema($this->connection);
        $this->connection->insert('sand_system_dept', ['id' => 1, 'name' => '总部', 'status' => 1]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testNonSuperCannotAssignRoleOutsideOwnPermissions(): void
    {
        $userId = $this->addUser('13800010001');
        $highRoleId = $this->addRole('高权角色', 'self', false);
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $highRoleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::USER_ASSIGN_ROLE]);

        try {
            $this->service()->assignRoles($userId, [$highRoleId], $limitedActor, 'req-assign-overreach', '127.0.0.1', 'phpunit');
            self::fail('操作人没有的权限不能通过角色授出');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$userId, $highRoleId],
        )));
    }

    public function testDisabledHighRoleStillFailsPermissionBoundaryBeforeValidation(): void
    {
        $userId = $this->addUser('13800010007');
        $highRoleId = $this->addRole('停用高权角色', 'self', false);
        $this->connection->executeStatement('UPDATE sand_system_role SET status = 0 WHERE id = ?', [$highRoleId]);
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $highRoleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::USER_ASSIGN_ROLE]);

        try {
            $this->service()->assignRoles($userId, [$highRoleId], $limitedActor, 'req-assign-disabled-high', '127.0.0.1', 'phpunit');
            self::fail('停用角色也不能绕过权限边界');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
    }

    public function testNonSuperCannotRewriteUserWhoseCurrentRoleExceedsAuthority(): void
    {
        $userId = $this->addUser('13800010002');
        $highRoleId = $this->addRole('既有高权角色', 'self', false);
        $lowRoleId = $this->addRole('普通角色', 'self', false);
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $highRoleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);
        $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $highRoleId]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::USER_ASSIGN_ROLE]);

        try {
            $this->service()->assignRoles($userId, [$lowRoleId], $limitedActor, 'req-assign-current-overreach', '127.0.0.1', 'phpunit');
            self::fail('目标当前角色超出操作人边界时，即使拟降权也不能改写');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(
            $highRoleId,
            OrgSql::int($this->connection->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$userId])),
        );
    }

    public function testNonSuperCannotAssignRoleOutsideOwnDataScope(): void
    {
        $userId = $this->addUser('13800010003');
        $roleId = $this->addRole('全域角色', 'all', false);
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => PermissionRegistry::USER_INDEX,
        ]);
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [
            PermissionRegistry::USER_ASSIGN_ROLE,
            PermissionRegistry::USER_INDEX,
        ]);

        try {
            $this->service()->assignRoles($userId, [$roleId], $limitedActor, 'req-assign-scope-overreach', '127.0.0.1', 'phpunit');
            self::fail('操作人数据范围覆盖不了的角色不能分配');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
    }

    public function testHighRiskRoleAssignmentRequiresExplicitConfirmation(): void
    {
        $userId = $this->addUser('13800010004');
        $roleId = $this->addRole('管理员角色', 'self', false);
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);
        $unconfirmedSuper = new OrgActor(0, '未二次验证超管', null, true, ['*']);

        try {
            $this->service()->assignRoles($userId, [$roleId], $unconfirmedSuper, 'req-assign-needs-confirm', '127.0.0.1', 'phpunit');
            self::fail('管理员角色分配缺少二次确认必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }

        $this->service()->assignRoles($userId, [$roleId], $this->superActor(), 'req-assign-confirmed', '127.0.0.1', 'phpunit', true);
        self::assertSame(1, OrgSql::int($this->connection->fetchOne('SELECT is_admin FROM sand_system_user WHERE id = ?', [$userId])));
    }

    public function testLastActiveSuperAdminSurvivesSequentialConcurrentStyleDemotions(): void
    {
        $superRoleId = $this->addRole('超管角色', 'all', true);
        $lowRoleId = $this->addRole('普通角色', 'self', false);
        $first = $this->addUser('13800010005', true);
        $second = $this->addUser('13800010006', true);
        $this->connection->insert('sand_system_user_role', ['user_id' => $first, 'role_id' => $superRoleId]);
        $this->connection->insert('sand_system_user_role', ['user_id' => $second, 'role_id' => $superRoleId]);

        $this->service()->assignRoles($first, [$lowRoleId], $this->superActor(), 'req-demote-first', '127.0.0.1', 'phpunit', true);
        self::assertSame(0, OrgSql::int($this->connection->fetchOne('SELECT is_super FROM sand_system_user WHERE id = ?', [$first])));

        try {
            $this->service()->assignRoles($second, [$lowRoleId], $this->superActor(), 'req-demote-last', '127.0.0.1', 'phpunit', true);
            self::fail('最后一名活跃超管不能被移除');
        } catch (OrgException $error) {
            self::assertSame(409, $error->status);
            self::assertSame('LAST_ADMIN', $error->errorCode);
        }
        self::assertSame(1, OrgSql::int($this->connection->fetchOne('SELECT is_super FROM sand_system_user WHERE id = ?', [$second])));
    }

    public function testCreatingAdminTierUserRequiresActiveSudoAndConfirm(): void
    {
        $superRoleId = $this->addRole('新建超管角色', 'all', true);
        $adminRoleId = $this->addRole('新建高危角色', 'self', false);
        $this->connection->insert('sand_system_role_permission', [
            'role_id' => $adminRoleId,
            'permission_code' => PermissionRegistry::USER_CREATE,
        ]);
        $this->connection->insert('sand_system_session', [
            'user_id' => 99,
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);
        $expired = new OrgActor(99, '过期超管', null, true, ['*'], (int) $this->connection->lastInsertId());
        $active = $this->superActor();
        $attempts = [
            '没有会话' => [new OrgActor(99, '无会话超管', null, true, ['*']), ['confirm' => true]],
            '二次验证过期' => [$expired, ['confirm' => true]],
            '缺少确认' => [$active, []],
        ];

        foreach ([$superRoleId, $adminRoleId] as $roleId) {
            $body = ['nickname' => '新管理员', 'phone' => '1380001002' . $roleId, 'password' => 'temp-pass-1', 'dept_id' => 1, 'role_ids' => [$roleId]];
            foreach ($attempts as $label => [$actor, $extra]) {
                try {
                    $this->service()->create($body + $extra, $actor, 'req-create-admin', '127.0.0.1', 'phpunit');
                    self::fail($label . '时不能新建管理员账号');
                } catch (OrgException $error) {
                    self::assertSame(403, $error->status, $label);
                    self::assertSame('SUDO_REQUIRED', $error->errorCode, $label);
                }
            }
            self::assertSame(0, OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_user WHERE phone = ?', [$body['phone']])));
            self::assertSame(0, OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_user_role WHERE role_id = ?', [$roleId])));

            $this->service()->create($body + ['confirm' => true], $active, 'req-create-admin-ok', '127.0.0.1', 'phpunit');
            self::assertSame(1, OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_user_role WHERE role_id = ?', [$roleId])));
        }
    }

    public function testCreateLocksActiveSupersBeforeRoles(): void
    {
        $roleId = $this->addRole('新建顺序角色', 'self', false);

        $this->service()->create([
            'nickname' => '新建顺序用户',
            'phone' => '13800010008',
            'password' => 'temp-pass-1',
            'dept_id' => 1,
            'role_ids' => [$roleId],
        ], $this->superActor(), 'req-create-lock-order', '127.0.0.1', 'phpunit');

        $connection = $this->connection;
        self::assertInstanceOf(OrderProbeConnection::class, $connection);
        $superPos = null;
        $rolePos = null;
        foreach ($connection->queries() as $index => $sql) {
            if ($superPos === null && str_contains($sql, 'FROM sand_system_user WHERE is_super')) {
                $superPos = $index;
            }
            if ($rolePos === null && str_contains($sql, 'FROM sand_system_role')) {
                $rolePos = $index;
            }
        }
        self::assertNotNull($superPos, '新建用户必须先锁活跃超管');
        self::assertNotNull($rolePos, '新建用户必须再核角色');
        self::assertLessThan($rolePos, $superPos);
    }

    public function testResetPasswordLocksActiveSupersBeforeTarget(): void
    {
        $userId = $this->addUser('13800010009');

        $this->service()->resetPassword($userId, 'N3w-pass-9922', $this->superActor(), 'req-reset-lock-order', '127.0.0.1', 'phpunit');

        $connection = $this->connection;
        self::assertInstanceOf(OrderProbeConnection::class, $connection);
        $superPos = null;
        $targetPos = null;
        foreach ($connection->queries() as $index => $sql) {
            if ($superPos === null && str_contains($sql, 'FROM sand_system_user WHERE is_super')) {
                $superPos = $index;
            }
            if ($targetPos === null && str_contains($sql, 'FROM sand_system_user WHERE id = :id') && str_contains($sql, 'FOR UPDATE')) {
                $targetPos = $index;
            }
        }
        self::assertNotNull($superPos, '重设密码必须先锁活跃超管');
        self::assertNotNull($targetPos, '重设密码必须再锁目标用户');
        self::assertLessThan($targetPos, $superPos);
    }

    private function service(): UserService
    {
        return new UserService($this->connection, new OrgAudit($this->connection), new OrgIdempotency(null));
    }

    private function superActor(): OrgActor
    {
        $this->connection->insert('sand_system_session', [
            'user_id' => 99,
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);

        return new OrgActor(99, '测试超管', null, true, ['*'], (int) $this->connection->lastInsertId());
    }

    private function addUser(string $phone, bool $super = false): int
    {
        $this->connection->insert('sand_system_user', [
            'phone' => $phone,
            'nickname' => '测试用户',
            'dept_id' => 1,
            'password_hash' => 'hash',
            'is_super' => $super ? 1 : 0,
            'is_admin' => $super ? 1 : 0,
            'status' => 1,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function addRole(string $name, string $scope, bool $super): int
    {
        $this->connection->insert('sand_system_role', [
            'name' => $name,
            'data_scope' => $scope,
            'is_super' => $super ? 1 : 0,
            'status' => 1,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function createSchema(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE sand_system_dept (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER NULL, leader_id INTEGER NULL, name VARCHAR(20) NOT NULL, status INTEGER NOT NULL DEFAULT 1, version INTEGER NOT NULL DEFAULT 1)');
        $connection->executeStatement('CREATE TABLE sand_system_post (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(20) NOT NULL, status INTEGER NOT NULL DEFAULT 1)');
        $connection->executeStatement('CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(20) NOT NULL, code VARCHAR(64) NULL, remark VARCHAR(100) NULL, is_system BOOLEAN NOT NULL DEFAULT 0, is_super BOOLEAN NOT NULL DEFAULT 0, status INTEGER NOT NULL DEFAULT 1, data_scope VARCHAR(32) NOT NULL DEFAULT \'self\', authz_version INTEGER NOT NULL DEFAULT 1, update_time DATETIME NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code VARCHAR(128) NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role_dept (role_id INTEGER NOT NULL, dept_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY AUTOINCREMENT, username VARCHAR(32) NULL, phone VARCHAR(20) NOT NULL, nickname VARCHAR(20) NOT NULL, email VARCHAR(64) NULL, avatar_file_id INTEGER NULL, dept_id INTEGER NULL, post_id INTEGER NULL, password_hash VARCHAR(255) NOT NULL, password_policy_tier VARCHAR(16) NULL, must_change_password BOOLEAN NOT NULL DEFAULT 0, must_change_reason VARCHAR(32) NULL, is_super BOOLEAN NOT NULL DEFAULT 0, is_admin BOOLEAN NOT NULL DEFAULT 0, status INTEGER NOT NULL DEFAULT 1, authz_version INTEGER NOT NULL DEFAULT 1, delete_time DATETIME NULL, last_login_time DATETIME NULL, password_changed_time DATETIME NULL, create_time DATETIME NULL, update_time DATETIME NULL, created_by INTEGER NULL, updated_by INTEGER NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_session (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, revoked_time DATETIME NULL, revoked_reason VARCHAR(32) NULL, sudo_until_time DATETIME NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, actor_type VARCHAR(8) NOT NULL, actor_id INTEGER NULL, actor_name VARCHAR(20) NOT NULL, module VARCHAR(64) NOT NULL, action VARCHAR(96) NOT NULL, action_text VARCHAR(255) NOT NULL, target_type VARCHAR(64) NOT NULL, target_id VARCHAR(64) NOT NULL, target_label VARCHAR(128) NOT NULL, succeeded BOOLEAN NOT NULL, changes TEXT NULL, ip VARCHAR(64) NULL, location VARCHAR(64) NOT NULL, device_label VARCHAR(64) NOT NULL, request_id VARCHAR(64) NOT NULL, create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    }
}
