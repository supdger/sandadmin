<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\OrgController;
use Sandadmin\Http\PrincipalProvider;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

#[Group('security')]
final class RbacSecurityTest extends SecurityCase
{
    public function testVerticalGateForbidden(): void
    {
        $reader = new OrgActor(7, '只读账号', null, false, [PermissionRegistry::USER_INDEX]);
        $kernel = $this->kernelWith($reader);
        $controller = new OrgController();
        $method = new \ReflectionMethod($controller, 'permit');
        $method->setAccessible(true);
        $request = new Request("GET /api/admin/v1/users HTTP/1.1\r\nHost: localhost\r\n\r\n");

        foreach ([PermissionRegistry::USER_CREATE, PermissionRegistry::ROLE_CREATE, PermissionRegistry::MENU_CREATE] as $permission) {
            try {
                $method->invoke($controller, $kernel, $request, $permission);
                self::fail('只读角色不能调用高权限写接口：' . $permission);
            } catch (OrgException $error) {
                self::assertSame(403, $error->status);
                self::assertSame('PERMISSION_DENIED', $error->errorCode);
            }
        }

        $allowed = $method->invoke($controller, $kernel, $request, PermissionRegistry::USER_INDEX);
        self::assertInstanceOf(OrgActor::class, $allowed);
    }

    public function testHorizontalDataScope(): void
    {
        $rootId = $this->addDept('安测总部');
        $childId = $this->addDept('安测分部', $rootId);
        $outsideId = $this->addDept('安测外部');
        $roleId = $this->addRole('安测部门管理员', 'dept_and_child');
        foreach ([PermissionRegistry::USER_INDEX, PermissionRegistry::USER_UPDATE, PermissionRegistry::USER_CREATE] as $permission) {
            $this->grant($roleId, $permission);
        }
        $managerId = $this->addUser($rootId, '13800121101', '安测部门经理');
        $insideId = $this->addUser($childId, '13800121102', '安测分部队员');
        $outsideUserId = $this->addUser($outsideId, '13800121103', '安测外部队员');
        $this->attachRole($managerId, $roleId);
        $this->attachRole($insideId, $roleId);
        $this->attachRole($outsideUserId, $roleId);
        $manager = $this->actorFor($managerId);

        $page = $this->kernel->users->search(['page_size' => 20], $manager);
        $ids = array_map(static fn (array $item): string => OrgSql::str($item['id'] ?? ''), $page['items']);
        self::assertContains((string) $managerId, $ids);
        self::assertContains((string) $insideId, $ids);
        self::assertNotContains((string) $outsideUserId, $ids);
        self::assertSame(2, $page['total']);

        $this->kernel->users->show($insideId, $manager);
        try {
            $this->kernel->users->show($outsideUserId, $manager);
            self::fail('跨部门读取必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }

        $body = [
            'nickname' => '安测外部改名',
            'phone' => '13800121103',
            'dept_id' => $outsideId,
            'role_ids' => [$roleId],
        ];
        try {
            $this->kernel->users->update($outsideUserId, $body, $manager, 'req-sec-outside', '127.0.0.1', 'phpunit');
            self::fail('跨部门修改必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }

        $move = [
            'nickname' => '安测分部队员',
            'phone' => '13800121102',
            'dept_id' => $outsideId,
            'role_ids' => [$roleId],
        ];
        try {
            $this->kernel->users->update($insideId, $move, $manager, 'req-sec-move', '127.0.0.1', 'phpunit');
            self::fail('不能把用户移出自己数据范围');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testRoleEscalationDenied(): void
    {
        $deptId = $this->addDept('安测授权部');
        $managerRoleId = $this->addRole('安测授权员', 'all');
        foreach ([PermissionRegistry::USER_INDEX, PermissionRegistry::USER_CREATE, PermissionRegistry::USER_ASSIGN_ROLE] as $permission) {
            $this->grant($managerRoleId, $permission);
        }
        $highRoleId = $this->addRole('安测高权角色', 'self');
        $this->grant($highRoleId, PermissionRegistry::USER_DELETE);
        $superRoleId = $this->addRole('安测超管角色', 'all', true);
        $managerId = $this->addUser($deptId, '13800121201', '安测授权管理员');
        $targetId = $this->addUser($deptId, '13800121202', '安测授权目标');
        $this->attachRole($managerId, $managerRoleId);
        $manager = $this->actorFor($managerId);

        try {
            $this->kernel->users->assignRoles($targetId, [$highRoleId], $manager, 'req-sec-high', '127.0.0.1', 'phpunit');
            self::fail('不能授出操作人没有的权限');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->assignRoles($targetId, [$superRoleId], $manager, 'req-sec-super', '127.0.0.1', 'phpunit');
            self::fail('非超管不能授出超管角色');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->create([
                'nickname' => '安测提权新人',
                'phone' => '13800121203',
                'password' => self::PASSWORD,
                'dept_id' => $deptId,
                'role_ids' => [$highRoleId],
            ], $manager, 'req-sec-create-high', '127.0.0.1', 'phpunit');
            self::fail('不能创建高过操作人权限的账号');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testSuperAccountsProtected(): void
    {
        $deptId = $this->addDept('安测超管部');
        $superRoleId = $this->addRole('安测超管持有角色', 'all', true);
        $ordinaryRoleId = $this->addRole('安测普通管理角色', 'all');
        foreach ([PermissionRegistry::USER_UPDATE, PermissionRegistry::USER_RESET_PASSWORD, PermissionRegistry::USER_DELETE, PermissionRegistry::USER_ASSIGN_ROLE] as $permission) {
            $this->grant($ordinaryRoleId, $permission);
        }
        $superId = $this->addUser($deptId, '13800121301', '安测超级管理员', true);
        $secondSuperId = $this->addUser($deptId, '13800121302', '安测第二超管', true);
        $ordinaryId = $this->addUser($deptId, '13800121303', '安测普通管理员');
        $this->attachRole($superId, $superRoleId, true);
        $this->attachRole($secondSuperId, $superRoleId, true);
        $this->attachRole($ordinaryId, $ordinaryRoleId);
        $ordinary = $this->actorFor($ordinaryId);
        $super = $this->actorFor($superId);

        try {
            $this->kernel->users->resetPassword($superId, 'Another123', $ordinary, 'req-sec-reset-super', '127.0.0.1', 'phpunit');
            self::fail('普通管理员不能重置超管密码');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
        try {
            $this->kernel->users->setStatus($superId, 2, $super, 'req-sec-self-disable', '127.0.0.1', 'phpunit');
            self::fail('超管不能停用自己');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
        }
        try {
            $this->kernel->users->remove($secondSuperId, $super, 'req-sec-delete-super', '127.0.0.1', 'phpunit');
            self::fail('超管账号不能删除');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
        }
        try {
            $this->kernel->users->assignRoles($superId, [$ordinaryRoleId], $super, 'req-sec-demote-self', '127.0.0.1', 'phpunit');
            self::fail('超管不能自行降权');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
        }
    }

    public function testRoleLockoutBlocked(): void
    {
        $deptId = $this->addDept('安测锁死部');
        $roleId = $this->addRole('安测权限管理员', 'all');
        foreach ([PermissionRegistry::ROLE_PERMISSION_UPDATE, PermissionRegistry::USER_INDEX] as $permission) {
            $this->grant($roleId, $permission);
        }
        $userId = $this->addUser($deptId, '13800121401', '安测权限管理员');
        $this->attachRole($userId, $roleId);
        $actor = $this->actorFor($userId);

        try {
            $this->kernel->roles->savePermissions($roleId, [
                'data_scope' => 'all',
                'permission_codes' => [PermissionRegistry::USER_INDEX],
                'base_version' => 1,
            ], $actor, 'req-sec-lockout', '127.0.0.1', 'phpunit');
            self::fail('不能清空自己的权限管理入口');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('SELF_LOCKOUT', $error->errorCode);
        }
    }

    private function kernelWith(OrgActor $actor): BizKernel
    {
        $base = $this->kernel;
        $principal = new class($actor) implements PrincipalProvider {
            public function __construct(private readonly OrgActor $actor)
            {
            }

            public function resolve(object $request): OrgActor
            {
                return $this->actor;
            }
        };

        return new BizKernel(
            $base->connection,
            $base->users,
            $base->depts,
            $base->roles,
            $base->posts,
            $base->dicts,
            $base->menus,
            $principal,
        );
    }
}
