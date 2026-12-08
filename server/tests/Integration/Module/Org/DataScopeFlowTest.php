<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Sandadmin\Module\Org\AuthzVersionService;
use Sandadmin\Module\Org\DataScopeResolver;
use Sandadmin\Module\Org\OrgActor;

/** 双库集成越权回归：真实递归部门 SQL、五类范围和版本递增都必须在 PostgreSQL/MySQL 同形生效。 */
final class DataScopeFlowTest extends OrgCase
{
    public function testFiveScopesAndMultiRoleUnionOnRealDatabase(): void
    {
        $root = $this->addDept('总部');
        $child = $this->addDept('门店', $root);
        $outside = $this->addDept('外部');
        $actorId = $this->addUser($root, '13710000001', '操作人');
        $resolver = new DataScopeResolver($this->conn);
        $actor = new OrgActor($actorId, '操作人', $root, false, []);

        foreach (['all', 'dept', 'dept_and_child', 'self'] as $scope) {
            $roleId = $this->addRole('范围' . $scope, $scope);
            $this->conn->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = ?', [$actorId]);
            $this->conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $roleId]);
            $constraint = $resolver->resolveForActor($actor);
            if ($scope === 'all') {
                self::assertTrue($constraint->unrestricted);
            } elseif ($scope === 'dept') {
                self::assertTrue($constraint->allowsDept($root));
                self::assertFalse($constraint->allowsDept($child));
            } elseif ($scope === 'dept_and_child') {
                self::assertTrue($constraint->allowsDept($child));
            } else {
                self::assertTrue($constraint->allowsUser($actorId, $outside));
                self::assertFalse($constraint->allowsDept($root));
            }
        }

        $this->conn->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = ?', [$actorId]);
        $custom = $this->addRole('指定外部', 'custom');
        $this->scopeRoleTo($custom, $outside);
        $self = $this->addRole('仅本人', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $custom]);
        $this->conn->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => $self]);
        $union = $resolver->resolveForActor($actor);

        self::assertTrue($union->allowsDept($outside));
        self::assertTrue($union->allowsUser($actorId, $root));
        self::assertFalse($union->allowsDept($root));

        $this->conn->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = ?', [$actorId]);
        self::assertTrue($resolver->resolveForActor($actor)->isDenied());
    }

    public function testAuthzVersionIncrementsMonotonicallyOnRealDatabase(): void
    {
        $dept = $this->addDept('版本部门');
        $userId = $this->addUser($dept, '13710000002', '版本用户');
        $service = new AuthzVersionService($this->conn);
        $before = $service->currentVersion($userId);

        self::assertSame(1, $before);
        self::assertSame(1, $service->bumpUsers([$userId], AuthzVersionService::CAUSE_USER_ROLES_CHANGED));
        self::assertSame(2, $service->currentVersion($userId));
        self::assertSame(1, $service->bumpUsers([$userId], AuthzVersionService::CAUSE_USER_ROLES_CHANGED));
        self::assertSame(3, $service->currentVersion($userId));
    }
}
