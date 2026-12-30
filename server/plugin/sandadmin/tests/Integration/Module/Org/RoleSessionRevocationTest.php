<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/** 角色授权变化会踢掉受影响会话，避免旧空闲分档继续放行。 */
final class RoleSessionRevocationTest extends OrgCase
{
    protected function setUp(): void
    {
        parent::setUp();
        IntegrationSnowflakeFactory::ensureRuntime();
    }

    public function testAssignRolesRevokesTargetSessions(): void
    {
        $deptId = $this->addDept('角色会话部门');
        $userId = $this->addUser($deptId, '13800018001', '被调角色用户');
        $otherId = $this->addUser($deptId, '13800018002', '无关用户');
        $roleId = $this->addRole('普通角色', 'self');
        $this->addSession($userId, 'assign-target-token');
        $this->addSession($otherId, 'assign-other-token');

        $this->users()->assignRoles($userId, [$roleId], $this->actor(), 'req-assign-role', '127.0.0.1', 'phpunit');

        self::assertSame('kicked', $this->revokedReason($userId, 'assign-target-token'));
        self::assertSame(2, $this->authzVersion($userId));
        self::assertNull($this->revokedReason($otherId, 'assign-other-token'));
    }

    public function testUserUpdateRevokesSessionsOnlyWhenRolesChange(): void
    {
        $deptId = $this->addDept('用户编辑部门');
        $userId = $this->addUser($deptId, '13800018005', '被编辑用户');
        $oldRoleId = $this->addRole('编辑前角色', 'self');
        $nextRoleId = $this->addRole('编辑后角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $oldRoleId]);
        $this->addSession($userId, 'update-role-token');

        $this->users()->update($userId, [
            'nickname' => '被编辑用户',
            'phone' => '13800018005',
            'dept_id' => $deptId,
            'role_ids' => [$nextRoleId],
        ], $this->actor(), 'req-update-role', '127.0.0.1', 'phpunit');

        self::assertSame('kicked', $this->revokedReason($userId, 'update-role-token'));
        self::assertSame(2, $this->authzVersion($userId));

        $this->addSession($userId, 'update-profile-token');
        $this->users()->update($userId, [
            'nickname' => '被编辑用户改名',
            'phone' => '13800018005',
            'dept_id' => $deptId,
            'role_ids' => [$nextRoleId],
        ], $this->actor(), 'req-update-profile', '127.0.0.1', 'phpunit');

        self::assertNull($this->revokedReason($userId, 'update-profile-token'));
        self::assertSame(2, $this->authzVersion($userId));
    }

    public function testUserUpdateRoleChangeRequiresSudo(): void
    {
        $deptId = $this->addDept('用户换角色sudo部门');
        $userId = $this->addUser($deptId, '13800018007', '被换角色用户');
        $oldRoleId = $this->addRole('换角色前普通角色', 'self');
        $nextRoleId = $this->addRole('换角色后普通角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $oldRoleId]);

        $operatorDeptId = $this->addDept('未验证操作者部门');
        $operatorId = $this->addUser($operatorDeptId, '13800018008', '未验证操作者');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = true, is_admin = true WHERE id = ?', [$operatorId]);
        $operator = new OrgActor($operatorId, '未验证操作者', null, true, ['*']);

        try {
            $this->users()->update($userId, [
                'nickname' => '被换角色用户',
                'phone' => '13800018007',
                'dept_id' => $deptId,
                'role_ids' => [$nextRoleId],
            ], $operator, 'req-update-role-sudo-missing', '127.0.0.1', 'phpunit');
            self::fail('普通角色之间调整也必须先完成二次验证');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }

        self::assertSame([$oldRoleId], array_map(
            static fn (mixed $roleId): int => OrgSql::int($roleId),
            $this->conn->fetchFirstColumn(
                'SELECT role_id FROM sand_system_user_role WHERE user_id = ?',
                [$userId],
            ),
        ));
    }

    public function testSavePermissionsRevokesHolderSessions(): void
    {
        $deptId = $this->addDept('权限会话部门');
        $userId = $this->addUser($deptId, '13800018003', '角色持有人');
        $otherId = $this->addUser($deptId, '13800018004', '无关用户');
        $roleId = $this->addRole('权限角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->addSession($userId, 'permission-target-token');
        $this->addSession($otherId, 'permission-other-token');

        $result = $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_CREATE],
            'base_version' => 1,
        ], $this->actor(), 'req-save-permissions', '127.0.0.1', 'phpunit');

        self::assertSame(1, $result['affected_users']);
        self::assertSame('kicked', $this->revokedReason($userId, 'permission-target-token'));
        self::assertSame(2, $this->authzVersion($userId));
        self::assertNull($this->revokedReason($otherId, 'permission-other-token'));
        self::assertSame(1, $this->authzVersion($otherId));
    }

    public function testSavePermissionsKeepsForeignLegacyGrantsAndDropsHiddenHostGrants(): void
    {
        $roleId = $this->addRole('历史授权角色', 'self');
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => 'plugin:legacy',
        ]);
        $this->conn->insert('sand_system_role_permission', [
            'role_id' => $roleId,
            'permission_code' => PermissionRegistry::FILE_DELETE,
        ]);

        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_CREATE],
            'base_version' => 1,
        ], $this->actor(), 'req-save-legacy-grants', '127.0.0.1', 'phpunit');

        $codes = $this->conn->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        );
        sort($codes);
        self::assertSame(['plugin:legacy', PermissionRegistry::USER_CREATE], $codes);
    }

    public function testSavePermissionsRejectsGrantOutsideActorPermissions(): void
    {
        $roleId = $this->addRole('受限授权角色', 'self');
        $limitedActor = new OrgActor(0, '受限管理员', null, false, [PermissionRegistry::ROLE_PERMISSION_UPDATE]);

        try {
            $this->roles()->savePermissions($roleId, [
                'data_scope' => 'self',
                'permission_codes' => [PermissionRegistry::USER_CREATE],
                'base_version' => 1,
            ], $limitedActor, 'req-save-denied', '127.0.0.1', 'phpunit');
            $this->fail('操作人没有的权限不能授出');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        $audit = $this->conn->fetchAssociative(
            'SELECT succeeded, action_text FROM sand_system_audit_log WHERE request_id = ?',
            ['req-save-denied'],
        );
        self::assertIsArray($audit);
        self::assertTrue(in_array($audit['succeeded'], [false, 0, '0'], true));
        self::assertSame('拒绝了角色受限授权角色的越级权限保存', $audit['action_text']);

        $ownedDeptId = $this->addDept('受限授权部门');
        $ownedUserId = $this->addUser($ownedDeptId, '13800018007', '受限管理员');
        $ownedSessionId = $this->addSudoSession($ownedUserId);
        $ownedActor = new OrgActor($ownedUserId, '受限管理员', null, false, [
            PermissionRegistry::ROLE_PERMISSION_UPDATE,
            PermissionRegistry::USER_INDEX,
        ], $ownedSessionId);
        $result = $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $ownedActor, 'req-save-owned', '127.0.0.1', 'phpunit');

        self::assertSame(0, $result['affected_users']);
        self::assertSame(
            PermissionRegistry::USER_INDEX,
            $this->conn->fetchOne('SELECT permission_code FROM sand_system_role_permission WHERE role_id = ?', [$roleId]),
        );
    }

    public function testPermissionTreeHasNoHostAiEntries(): void
    {
        $tree = $this->roles()->permissionTree();
        foreach ($tree['items'] as $group) {
            self::assertContains($group['group_key'], ['org', 'system', 'data']);
            $menus = $group['menus'] ?? null;
            self::assertIsArray($menus);
            foreach ($menus as $menu) {
                self::assertIsArray($menu);
                $menuKey = $menu['menu_key'] ?? null;
                self::assertIsString($menuKey);
                self::assertStringStartsWith('system:', $menuKey);
                $actions = $menu['actions'] ?? null;
                self::assertIsArray($actions);
                foreach ($actions as $action) {
                    self::assertIsArray($action);
                    $code = $action['code'] ?? null;
                    self::assertIsString($code);
                    self::assertStringStartsWith('system:', $code);
                }
            }
        }
    }

    public function testSavePermissionsKeepsLegacyPluginGrants(): void
    {
        $roleId = $this->addRole('兼容授权角色', 'self');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'legacy_provider:page:read']);
        $this->conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'sand_old:page:read']);

        $this->roles()->savePermissions($roleId, [
            'data_scope' => 'self',
            'permission_codes' => [PermissionRegistry::USER_INDEX],
            'base_version' => 1,
        ], $this->actor(), 'req-save-legacy-permissions', '127.0.0.1', 'phpunit');

        $codes = $this->conn->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        );
        self::assertSame(['legacy_provider:page:read', 'sand_old:page:read', PermissionRegistry::USER_INDEX], $codes);
    }

    public function testSavePermissionsRejectsUnknownLegacyGrantNotAlreadyHeld(): void
    {
        $roleId = $this->addRole('新增旧码角色', 'self');

        try {
            $this->roles()->savePermissions($roleId, [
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

    public function testSetStatusRevokesHolderSessions(): void
    {
        $deptId = $this->addDept('角色启停部门');
        $userId = $this->addUser($deptId, '13800018006', '启停持有人');
        $roleId = $this->addRole('启停角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->addSession($userId, 'status-target-token');

        $this->roles()->setStatus($roleId, 2, $this->actor(), 'req-role-disable', '127.0.0.1', 'phpunit');

        self::assertSame('kicked', $this->revokedReason($userId, 'status-target-token'));
        self::assertSame(2, $this->authzVersion($userId));
    }

    private function users(): UserService
    {
        return new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }

    private function roles(): RoleService
    {
        return new RoleService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }

    private function actor(): OrgActor
    {
        $suffix = (string) random_int(10000000, 99999999);
        $deptId = $this->addDept('操作者部门' . $suffix);
        $userId = $this->addUser($deptId, '138' . $suffix, '测试账号');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = true, is_admin = true WHERE id = ?', [$userId]);
        $sessionId = $this->addSudoSession($userId);

        return new OrgActor($userId, '测试账号', null, true, ['*'], $sessionId);
    }

    private function addSudoSession(int $userId): int
    {
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 86400),
            'sudo_until_time' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function addSession(int $userId, string $token): void
    {
        $dialect = SqlDialect::fromConnection($this->conn);
        $this->conn->executeStatement(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (?, ?, \'password\', \'127.0.0.1\', CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(1, 'hour') . ')',
            [$userId, hash('sha256', $token)],
        );
    }

    private function revokedReason(int $userId, string $token): ?string
    {
        $reason = $this->conn->fetchOne(
            'SELECT revoked_reason FROM sand_system_session WHERE user_id = ? AND token_hash = ?',
            [$userId, hash('sha256', $token)],
        );

        return is_string($reason) ? $reason : null;
    }

    private function authzVersion(int $userId): int
    {
        return OrgSql::int($this->conn->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = ?',
            [$userId],
        ));
    }
}
