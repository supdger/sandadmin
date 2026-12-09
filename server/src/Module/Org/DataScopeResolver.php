<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\DataScope;
use Sandadmin\Domain\Auth\DataScopeConstraint;
use Sandadmin\Domain\Auth\DataScopeException;

/**
 * 按当前用户启用角色解析数据范围并求并集。
 * 无任何可缓存请求态；角色缺失、范围缺失或范围不认识时返回全拒，绝不降级放行。
 */
final class DataScopeResolver
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function resolveForActor(OrgActor $actor): DataScopeConstraint
    {
        if ($actor->isSuper) {
            return DataScopeConstraint::allowAll();
        }
        if ($actor->userId <= 0) {
            return DataScopeConstraint::deny();
        }
        $user = $this->connection->fetchAssociative(
            'SELECT id, dept_id, is_super, status FROM sand_system_user WHERE id = :id AND delete_time IS NULL',
            ['id' => $actor->userId],
        );
        if ($user === false || OrgSql::int($user['status'] ?? 2) !== 1) {
            return DataScopeConstraint::deny();
        }
        if ($this->truthy($user['is_super'] ?? null)) {
            return DataScopeConstraint::allowAll();
        }
        $ownDeptId = ($user['dept_id'] ?? null) === null ? null : OrgSql::int($user['dept_id']);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.id, r.data_scope, r.status FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = :id ORDER BY r.id',
            ['id' => $actor->userId],
        );
        if ($rows === []) {
            return DataScopeConstraint::deny();
        }

        $hasAll = false;
        $hasSelf = false;
        $hasDept = false;
        $hasDeptTree = false;
        $customRoleIds = [];
        foreach ($rows as $row) {
            if (OrgSql::int($row['status'] ?? 2) !== 1) {
                continue;
            }
            try {
                $scope = DataScope::parse($row['data_scope'] ?? null);
            } catch (DataScopeException) {
                return DataScopeConstraint::deny();
            }
            if ($scope === DataScope::All) {
                $hasAll = true;
            } elseif ($scope === DataScope::SelfOnly) {
                $hasSelf = true;
            } elseif ($scope === DataScope::Dept) {
                $hasDept = true;
            } elseif ($scope === DataScope::DeptAndChild) {
                $hasDeptTree = true;
            } elseif ($scope === DataScope::Custom) {
                $customRoleIds[] = OrgSql::int($row['id'] ?? null);
            }
        }
        if ($hasAll) {
            return DataScopeConstraint::allowAll();
        }

        $customDeptIds = $this->customDeptIds($customRoleIds);
        $treeDeptIds = [];
        if ($hasDeptTree && $ownDeptId !== null) {
            $treeDeptIds = $this->deptAndChildren($ownDeptId);
        }

        return DataScopeConstraint::restrict(
            $hasSelf ? $actor->userId : null,
            ($hasDept || $hasDeptTree) ? $ownDeptId : null,
            $treeDeptIds,
            $customDeptIds,
        );
    }

    /**
     * @param list<int> $roleIds
     *
     * @return list<int>
     */
    private function customDeptIds(array $roleIds): array
    {
        $roleIds = array_values(array_unique(array_filter($roleIds, static fn (int $id): bool => $id > 0)));
        if ($roleIds === []) {
            return [];
        }
        $ids = [];
        foreach ($this->connection->iterateColumn(
            'SELECT DISTINCT dept_id FROM sand_system_role_dept WHERE role_id IN (:role_ids)',
            ['role_ids' => $roleIds],
            ['role_ids' => ArrayParameterType::INTEGER],
        ) as $deptId) {
            if (is_numeric($deptId) && (int) $deptId > 0 && !in_array((int) $deptId, $ids, true)) {
                $ids[] = (int) $deptId;
            }
        }

        return $ids;
    }

    /**
     * 递归取本部门及下级。UNION 去重可让异常成环的部门树收敛；
     * 根不存在时返回空数组，由上层自然形成零授权。
     *
     * @return list<int>
     */
    private function deptAndChildren(int $deptId): array
    {
        $rows = $this->connection->iterateColumn(
            'WITH RECURSIVE tree AS ('
            . ' SELECT id FROM sand_system_dept WHERE id = :id'
            . ' UNION SELECT d.id FROM sand_system_dept d JOIN tree t ON d.parent_id = t.id'
            . ') SELECT id FROM tree',
            ['id' => $deptId],
        );
        $ids = [];
        foreach ($rows as $row) {
            if (is_numeric($row) && (int) $row > 0 && !in_array((int) $row, $ids, true)) {
                $ids[] = (int) $row;
            }
        }

        return $ids;
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }
}
