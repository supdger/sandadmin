<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\RoleService;

/** 双库角色授权上限回归：非超管只能把不超过自己权限集与数据范围的授权写进角色。 */
final class RoleWriteAuthorizationTest extends OrgCase
{
    public function testSavePermissionsRejectsCodesOutsideActorPermissionSet(): void
    {
        [$actor, $targetRoleId] = $this->fixture(['system:role:permission:update']);
        $staleActor = new OrgActor(
            $actor->userId,
            $actor->name,
            $actor->deptId,
            false,
            ['system:role:permission:update', 'system:user:delete'],
        );
        $baseVersion = $this->baseVersion($targetRoleId);

        try {
            $this->roles()->savePermissions($targetRoleId, [
                'data_scope' => 'self',
                'dept_ids' => [],
                'permission_codes' => ['system:user:delete'],
                'base_version' => $baseVersion,
            ], $staleActor, 'req-role-grant-codes', '127.0.0.1', null);
            self::fail('角色授出权限超过操作人权限集时不能保存');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ?',
            [$targetRoleId],
        )));
    }

    public function testSavePermissionsRejectsBroaderDataScope(): void
    {
        [$actor, $targetRoleId] = $this->fixture(['system:role:permission:update'], 'dept');
        $baseVersion = $this->baseVersion($targetRoleId);

        try {
            $this->roles()->savePermissions($targetRoleId, [
                'data_scope' => 'all',
                'dept_ids' => [],
                'permission_codes' => [],
                'base_version' => $baseVersion,
            ], $actor, 'req-role-grant-scope', '127.0.0.1', null);
            self::fail('受限操作人不能给角色授出全量数据范围');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame('self', $this->conn->fetchOne('SELECT data_scope FROM sand_system_role WHERE id = ?', [$targetRoleId]));
    }

    public function testSavePermissionsRejectsCustomDeptOutsideActorScope(): void
    {
        [$actor, $targetRoleId, $deptId] = $this->fixture(['system:role:permission:update'], 'custom');
        $outsideDeptId = $this->addDept('授权上限外部部门');
        $this->scopeRoleTo(OrgSql::int($this->conn->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$actor->userId])), $deptId);
        $baseVersion = $this->baseVersion($targetRoleId);

        try {
            $this->roles()->savePermissions($targetRoleId, [
                'data_scope' => 'custom',
                'dept_ids' => [$outsideDeptId],
                'permission_codes' => [],
                'base_version' => $baseVersion,
            ], $actor, 'req-role-grant-custom', '127.0.0.1', null);
            self::fail('受限操作人不能给角色授出自己看不到的自定义部门');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame([], $this->roleDeptIds($targetRoleId));
    }

    public function testSavePermissionsAllowsGrantWithinActorLimits(): void
    {
        [$actor, $targetRoleId, $deptId] = $this->fixture(['system:role:permission:update', 'system:user:index'], 'dept');
        $holderId = $this->addUser($deptId, '13714000003', '范围内持有人');
        $this->conn->insert('sand_system_user_role', ['user_id' => $holderId, 'role_id' => $targetRoleId]);
        $staleActor = new OrgActor($actor->userId, $actor->name, $actor->deptId, false, ['system:role:permission:update']);
        $baseVersion = $this->baseVersion($targetRoleId);

        $result = $this->roles()->savePermissions($targetRoleId, [
            'data_scope' => 'dept',
            'dept_ids' => [],
            'permission_codes' => ['system:user:index'],
            'base_version' => $baseVersion,
        ], $staleActor, 'req-role-grant-ok', '127.0.0.1', null);

        self::assertSame(1, $result['affected_users']);
        self::assertSame('dept', $this->conn->fetchOne('SELECT data_scope FROM sand_system_role WHERE id = ?', [$targetRoleId]));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ? AND permission_code = ?',
            [$targetRoleId, 'system:user:index'],
        )));
    }

    public function testSavePermissionsRejectsExistingHolderOutsideActorScope(): void
    {
        [$actor, $targetRoleId] = $this->fixture(['system:role:permission:update', 'system:user:index'], 'dept_and_child');
        $outsideDeptId = $this->addDept('范围外持有人部门');
        $holderId = $this->addUser($outsideDeptId, '13714000002', '范围外持有人');
        $this->conn->insert('sand_system_user_role', ['user_id' => $holderId, 'role_id' => $targetRoleId]);
        $baseVersion = $this->baseVersion($targetRoleId);

        try {
            $this->roles()->savePermissions($targetRoleId, [
                'data_scope' => 'dept_and_child',
                'dept_ids' => [],
                'permission_codes' => ['system:user:index'],
                'base_version' => $baseVersion,
            ], $actor, 'req-role-holder-scope', '127.0.0.1', null);
            self::fail('角色已有持有人的实际数据范围也不能越过操作人');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame('self', $this->conn->fetchOne('SELECT data_scope FROM sand_system_role WHERE id = ?', [$targetRoleId]));
    }

    public function testSavePermissionsAllowsSuperByExistingRule(): void
    {
        $deptId = $this->addDept('超管授权部门');
        $actorId = $this->addUser($deptId, '13714000004', '超管操作人');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = ? WHERE id = ?', [true, $actorId]);
        $targetRoleId = $this->addRole('超管授权目标', 'self');
        $baseVersion = $this->baseVersion($targetRoleId);
        $actor = new OrgActor($actorId, '超管操作人', $deptId, true, ['*']);

        $this->roles()->savePermissions($targetRoleId, [
            'data_scope' => 'all',
            'dept_ids' => [],
            'permission_codes' => ['system:user:delete'],
            'base_version' => $baseVersion,
        ], $actor, 'req-role-grant-super', '127.0.0.1', null);

        self::assertSame('all', $this->conn->fetchOne('SELECT data_scope FROM sand_system_role WHERE id = ?', [$targetRoleId]));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ? AND permission_code = ?',
            [$targetRoleId, 'system:user:delete'],
        )));
    }

    public function testSavePermissionsRejectsPermissionFromDisabledActorRole(): void
    {
        [$actor, $targetRoleId] = $this->fixture(['system:role:permission:update'], 'dept');
        $actorRoleId = OrgSql::int($this->conn->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$actor->userId]));
        $this->conn->executeStatement('UPDATE sand_system_role SET status = 2 WHERE id = ?', [$actorRoleId]);
        $baseVersion = $this->baseVersion($targetRoleId);

        try {
            $this->roles()->savePermissions($targetRoleId, [
                'data_scope' => 'self',
                'dept_ids' => [],
                'permission_codes' => ['system:role:permission:update'],
                'base_version' => $baseVersion,
            ], $actor, 'req-role-disabled-actor-role', '127.0.0.1', null);
            self::fail('停用角色里的权限不能继续算作操作人当前持有权限');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id = ?',
            [$targetRoleId],
        )));
    }

    public function testUpdateRejectsExistingRoleGrantOutsideActorPermissionSet(): void
    {
        [$actor, $targetRoleId] = $this->fixture(['system:role:update'], 'dept');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $targetRoleId, 'permission_code' => 'system:user:delete']);

        try {
            $this->roles()->update($targetRoleId, ['name' => '越权角色改名'], $actor, 'req-role-update-denied', '127.0.0.1', null);
            self::fail('受限操作人不能编辑已超出自己权限集的角色');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame('角色授权目标', $this->conn->fetchOne('SELECT name FROM sand_system_role WHERE id = ?', [$targetRoleId]));
    }

    public function testSetStatusRejectsEnablingRoleOutsideActorScope(): void
    {
        [$actor, $targetRoleId] = $this->fixture(['system:role:update'], 'dept');
        $this->conn->executeStatement('UPDATE sand_system_role SET data_scope = ?, status = 2 WHERE id = ?', ['all', $targetRoleId]);

        try {
            $this->roles()->setStatus($targetRoleId, 1, $actor, 'req-role-enable-denied', '127.0.0.1', null);
            self::fail('受限操作人不能启用数据范围超过自己的角色');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(2, OrgSql::int($this->conn->fetchOne('SELECT status FROM sand_system_role WHERE id = ?', [$targetRoleId])));
    }

    public function testRemoveRejectsReplacementRoleOutsideActorPermissionSet(): void
    {
        [$actor, $targetRoleId, $deptId] = $this->fixture(['system:role:delete'], 'dept');
        $holderId = $this->addUser($deptId, '13714000005', '待换角持有人');
        $this->conn->insert('sand_system_user_role', ['user_id' => $holderId, 'role_id' => $targetRoleId]);
        $replacementRoleId = $this->addRole('越权替换角色', 'self');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $replacementRoleId, 'permission_code' => 'system:user:delete']);

        try {
            $this->roles()->remove($targetRoleId, $replacementRoleId, $actor, 'req-role-remove-denied', '127.0.0.1', null);
            self::fail('删除角色时不能把持有人换进超出操作人权限集的替换角色');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE id = ?', [$targetRoleId])));
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$holderId, $replacementRoleId],
        )));
    }

    public function testRemoveRejectsReplacementRoleOutsideActorScope(): void
    {
        [$actor, $targetRoleId, $deptId] = $this->fixture(['system:role:delete'], 'dept');
        $holderId = $this->addUser($deptId, '13714000006', '待换角范围持有人');
        $this->conn->insert('sand_system_user_role', ['user_id' => $holderId, 'role_id' => $targetRoleId]);
        $replacementRoleId = $this->addRole('越权范围替换角色', 'all');

        try {
            $this->roles()->remove($targetRoleId, $replacementRoleId, $actor, 'req-role-remove-scope-denied', '127.0.0.1', null);
            self::fail('删除角色时不能把持有人换进数据范围超出操作人的替换角色');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE id = ?', [$targetRoleId])));
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$holderId, $replacementRoleId],
        )));
    }

    public function testCopyRoleRejectsGrantOutsideActorLimits(): void
    {
        [$actor, , $deptId] = $this->fixture(['system:role:create', 'system:user:index'], 'dept');
        unset($deptId);
        $sourceRoleId = $this->addRole('复制越权源', 'all');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $sourceRoleId, 'permission_code' => 'system:user:index']);

        try {
            $this->roles()->copy($sourceRoleId, ['name' => '复制越权副本'], $actor, 'req-role-copy-denied', '127.0.0.1', null);
            self::fail('受限操作人不能复制出超出自己数据范围的授权');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE name = ?',
            ['复制越权副本'],
        )));
    }

    public function testCopyRoleRejectsPermissionOutsideActorPermissionSet(): void
    {
        [$actor] = $this->fixture(['system:role:create', 'system:user:index'], 'all');
        $sourceRoleId = $this->addRole('复制权限越权源', 'self');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $sourceRoleId, 'permission_code' => 'system:user:delete']);

        try {
            $this->roles()->copy($sourceRoleId, ['name' => '复制权限越权副本'], $actor, 'req-role-copy-code-denied', '127.0.0.1', null);
            self::fail('复制不能绕过角色权限上限');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE name = ?',
            ['复制权限越权副本'],
        )));
    }

    /**
     * @param list<string> $permissionCodes
     * @return array{0: OrgActor, 1: int, 2: int}
     */
    private function fixture(array $permissionCodes, string $actorScope = 'self'): array
    {
        $deptId = $this->addDept('角色授权部门');
        $actorId = $this->addUser($deptId, '13714000001', '角色授权操作人');
        $actorRoleId = $this->addRole('角色授权操作角色', $actorScope);
        foreach ($permissionCodes as $code) {
            $this->conn->insert('sand_system_role_permission', ['role_id' => $actorRoleId, 'permission_code' => $code]);
        }
        $this->conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $actorRoleId]);
        $targetRoleId = $this->addRole('角色授权目标', 'self');
        $actor = new OrgActor($actorId, '角色授权操作人', $deptId, false, $permissionCodes);

        return [$actor, $targetRoleId, $deptId];
    }

    private function baseVersion(int $roleId): int
    {
        return OrgSql::int($this->conn->fetchOne('SELECT authz_version FROM sand_system_role WHERE id = ?', [$roleId]));
    }

    private function roles(): RoleService
    {
        return new RoleService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }
}
