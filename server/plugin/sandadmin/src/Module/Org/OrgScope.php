<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;

/** 组织数据范围计算：null 表示不限部门，空数组表示只能看自己。 */
final class OrgScope
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return list<int>|null */
    public function actorDeptIds(OrgActor $actor): ?array
    {
        if ($actor->isSuper) {
            return null;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.data_scope, rd.dept_id FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' LEFT JOIN sand_system_role_dept rd ON rd.role_id = r.id'
            . ' WHERE ur.user_id = :actor',
            ['actor' => $actor->userId],
        );
        if ($rows === []) {
            return [];
        }
        $ids = [];
        $ownDept = false;
        $ownTree = false;
        foreach ($rows as $row) {
            $scope = OrgSql::str($row['data_scope'] ?? 'self');
            if ($scope === 'all') {
                return null;
            }
            if ($scope === 'dept') {
                $ownDept = true;
            } elseif ($scope === 'dept_and_child') {
                $ownTree = true;
            } elseif ($scope === 'custom' && is_numeric($row['dept_id'] ?? null)) {
                $ids[] = (int) $row['dept_id'];
            }
        }
        if (($ownDept || $ownTree) && $actor->deptId !== null) {
            if ($ownTree) {
                foreach ($this->deptAndChildren($actor->deptId) as $deptId) {
                    $ids[] = $deptId;
                }
            } else {
                $ids[] = $actor->deptId;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    public function deptAndChildren(int $deptId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'WITH RECURSIVE tree AS ('
            . ' SELECT id FROM sand_system_dept WHERE id = :id'
            . ' UNION ALL SELECT d.id FROM sand_system_dept d JOIN tree t ON d.parent_id = t.id'
            . ') SELECT id FROM tree',
            ['id' => $deptId],
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = OrgSql::int($row);
        }
        if ($ids === []) {
            throw OrgException::deptNotFound();
        }

        return $ids;
    }

    /**
     * 角色数据范围保存不能超过操作者自己的可见部门。
     *
     * @param list<int> $deptIds
     */
    public function assertWritable(string $scope, array $deptIds, int $roleId, OrgActor $actor): void
    {
        $actorDeptIds = $this->actorDeptIds($actor);
        if ($actorDeptIds === null) {
            return;
        }
        if ($scope === 'all') {
            throw OrgException::denied();
        }
        $visibleDeptIds = [];
        if ($scope === 'custom') {
            $visibleDeptIds = $deptIds;
        } elseif ($scope === 'dept' || $scope === 'dept_and_child') {
            $holderDeptIds = $this->connection->fetchFirstColumn(
                'SELECT DISTINCT u.dept_id FROM sand_system_user_role ur'
                . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
                . ' WHERE ur.role_id = :role_id AND u.dept_id IS NOT NULL',
                ['role_id' => $roleId],
            );
            foreach ($holderDeptIds as $deptId) {
                if (!is_numeric($deptId)) {
                    continue;
                }
                if ($scope === 'dept') {
                    $visibleDeptIds[] = (int) $deptId;
                } else {
                    foreach ($this->deptAndChildren((int) $deptId) as $childDeptId) {
                        $visibleDeptIds[] = $childDeptId;
                    }
                }
            }
        }
        foreach (array_values(array_unique($visibleDeptIds)) as $deptId) {
            if (!in_array($deptId, $actorDeptIds, true)) {
                throw OrgException::denied();
            }
        }
    }
}
