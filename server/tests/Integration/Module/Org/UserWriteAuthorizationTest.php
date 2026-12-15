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
use Sandadmin\Module\Org\UserService;

/** 双库写授权重验：入口权限、可授予权限集和超管 sudo 都以事务内fresh行而不是请求快照为准。 */
final class UserWriteAuthorizationTest extends OrgCase
{
    public function testCreateRevalidatesEntryPermissionInsideWriteTransaction(): void
    {
        [$actor, , $roleId, $deptId] = $this->fixture([]);
        $body = $this->userBody('新建拒绝', $deptId, [$roleId]);
        $body['phone'] = '13713000011';
        $body['password'] = 'Temp12345';

        try {
            $this->users()->create($body, $actor, 'req-create-perm', '127.0.0.1', null);
            self::fail('操作人当前角色没有用户新建权限时不能凭请求快照放行');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE phone = ?',
            ['13713000011'],
        )));
    }

    public function testCreateRevalidatesGrantablePermissionSetInsideWriteTransaction(): void
    {
        [$actor, , , $deptId] = $this->fixture(['system:user:create']);
        $grantRoleId = $this->addRole('新建越权角色', 'self');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $grantRoleId, 'permission_code' => 'system:user:delete']);
        $body = $this->userBody('新建越权', $deptId, [$grantRoleId]);
        $body['phone'] = '13713000012';
        $body['password'] = 'Temp12345';

        try {
            $this->users()->create($body, $actor, 'req-create-grant', '127.0.0.1', null);
            self::fail('新建用户授出权限超过操作人当前权限集时不能保存');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE phone = ?',
            ['13713000012'],
        )));
    }

    public function testUpdateRevalidatesEntryPermissionInsideWriteTransaction(): void
    {
        [$actor, $targetId, $roleId, $deptId] = $this->fixture(['system:user:index']);
        $before = OrgSql::str($this->conn->fetchOne('SELECT nickname FROM sand_system_user WHERE id = ?', [$targetId]));

        try {
            $this->users()->update($targetId, $this->userBody('事务内拒绝', $deptId, [$roleId]), $actor, 'req-write-perm', '127.0.0.1', null);
            self::fail('操作人当前角色没有用户写权限时不能凭请求快照放行');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame($before, OrgSql::str($this->conn->fetchOne('SELECT nickname FROM sand_system_user WHERE id = ?', [$targetId])));
    }

    public function testAssignRolesRevalidatesGrantablePermissionSetInsideWriteTransaction(): void
    {
        [$actor, $targetId] = $this->fixture(['system:user:assign-role']);
        $grantRoleId = $this->addRole('越权角色', 'self');
        $this->conn->insert('sand_system_role_permission', ['role_id' => $grantRoleId, 'permission_code' => 'system:user:delete']);

        try {
            $this->users()->assignRoles($targetId, [$grantRoleId], $actor, 'req-write-grant', '127.0.0.1', null);
            self::fail('角色授出权限超过操作人当前权限集时不能保存');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$targetId, $grantRoleId],
        )));
    }

    public function testAssignRolesRejectsBroaderPostGrantDataScopeForOtherUser(): void
    {
        [$actor, $targetId, , $deptId] = $this->fixture(['system:user:assign-role']);
        $actorRoleId = OrgSql::int($this->conn->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$actor->userId]));
        $this->conn->update('sand_system_role', ['data_scope' => 'dept'], ['id' => $actorRoleId]);
        $broadRoleId = $this->addRole('全行数据角色', 'all');

        try {
            $this->users()->assignRoles($targetId, [$broadRoleId], $actor, 'req-write-scope-proxy', '127.0.0.1', null);
            self::fail('受限操作人不能给他人授出更宽数据范围');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$targetId, $broadRoleId],
        )));
    }

    public function testAssignRolesRejectsBroaderPostGrantDataScopeForSelf(): void
    {
        [$actor, , , $deptId] = $this->fixture(['system:user:assign-role']);
        $actorRoleId = OrgSql::int($this->conn->fetchOne('SELECT role_id FROM sand_system_user_role WHERE user_id = ?', [$actor->userId]));
        $this->conn->update('sand_system_role', ['data_scope' => 'dept'], ['id' => $actorRoleId]);
        $broadRoleId = $this->addRole('自授全行角色', 'all');

        try {
            $this->users()->assignRoles($actor->userId, [$broadRoleId], $actor, 'req-write-scope-self', '127.0.0.1', null);
            self::fail('受限操作人不能给自己授出更宽数据范围');
        } catch (OrgException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$actor->userId, $broadRoleId],
        )));
    }

    public function testSuperUserWriteRequiresLiveSudoSessionInsideWriteTransaction(): void
    {
        [$actor] = $this->fixture([], true);
        $deptId = $this->addDept('超管目标部门');
        $targetId = $this->addUser($deptId, '13713000003', '超管目标');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = ? WHERE id = ?', [true, $targetId]);
        $oldHash = OrgSql::str($this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$targetId]));

        try {
            $this->users()->resetPassword($targetId, 'Reset12345', $actor, 'req-write-sudo', '127.0.0.1', null);
            self::fail('没有 sudo 窗口时不能改写超管凭证');
        } catch (OrgException $error) {
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }
        self::assertSame($oldHash, OrgSql::str($this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$targetId])));

        $this->conn->insert('sand_system_session', [
            'user_id' => $actor->userId,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'credential_version' => 1,
            'expire_time' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
            'sudo_until_time' => (new \DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s'),
            'sudo_scope' => 'general',
        ]);
        $sessionId = (int) $this->conn->lastInsertId();
        $sudoActor = new OrgActor($actor->userId, $actor->name, $actor->deptId, true, ['*'], true, $sessionId);
        $this->users()->resetPassword($targetId, 'Reset12345', $sudoActor, 'req-write-sudo-ok', '127.0.0.1', null);

        self::assertNotSame($oldHash, OrgSql::str($this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$targetId])));
    }

    public function testMfaRebindWindowDoesNotCountAsGeneralSudo(): void
    {
        [$actor] = $this->fixture([], true);
        $deptId = $this->addDept('重绑目标部门');
        $targetId = $this->addUser($deptId, '13713000004', '重绑目标');
        $this->conn->executeStatement('UPDATE sand_system_user SET is_super = ? WHERE id = ?', [true, $targetId]);
        $oldHash = OrgSql::str($this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$targetId]));
        $this->conn->insert('sand_system_session', [
            'user_id' => $actor->userId,
            'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'credential_version' => 1,
            'expire_time' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
            'sudo_until_time' => (new \DateTimeImmutable('+3 minutes'))->format('Y-m-d H:i:s'),
            'sudo_scope' => 'mfa_rebind',
        ]);
        $sessionId = (int) $this->conn->lastInsertId();
        $rebindActor = new OrgActor($actor->userId, $actor->name, $actor->deptId, true, ['*'], true, $sessionId);

        try {
            $this->users()->resetPassword($targetId, 'Reset12345', $rebindActor, 'req-write-rebind', '127.0.0.1', null);
            self::fail('mfa_rebind 短窗只能重绑双因素，不能当 general sudo 用');
        } catch (OrgException $error) {
            self::assertSame('SUDO_REQUIRED', $error->errorCode);
        }
        self::assertSame($oldHash, OrgSql::str($this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$targetId])));
    }

    /**
     * @param list<string> $permissionCodes
     * @return array{0: OrgActor, 1: int, 2: int, 3: int}
     */
    private function fixture(array $permissionCodes, bool $superActor = false): array
    {
        $deptId = $this->addDept('写授权部门');
        $actorId = $this->addUser($deptId, '13713000001', '写授权操作人');
        if ($superActor) {
            $this->conn->executeStatement('UPDATE sand_system_user SET is_super = ? WHERE id = ?', [true, $actorId]);
        }
        $targetId = $this->addUser($deptId, '13713000002', '写授权目标');
        $roleId = $this->addRole('写授权角色', 'all');
        foreach ($permissionCodes as $code) {
            $this->conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => $code]);
        }
        $this->conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $roleId]);
        $this->conn->insert('sand_system_user_role', ['user_id' => $targetId, 'role_id' => $roleId]);
        $actor = new OrgActor($actorId, '写授权操作人', $deptId, $superActor, $superActor ? ['*'] : ['system:user:update', 'system:user:assign-role']);

        return [$actor, $targetId, $roleId, $deptId];
    }

    /**
     * @param list<int> $roleIds
     * @return array<string, mixed>
     */
    private function userBody(string $nickname, int $deptId, array $roleIds): array
    {
        return [
            'username' => null,
            'phone' => '13713000002',
            'nickname' => $nickname,
            'email' => null,
            'dept_id' => $deptId,
            'post_id' => null,
            'role_ids' => $roleIds,
            'status' => 1,
        ];
    }

    private function users(): UserService
    {
        return new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }
}
