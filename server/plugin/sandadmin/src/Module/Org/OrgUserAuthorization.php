<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * 用户写操作的统一授权边界。调用方必须先开事务并用 lockUser 锁住目标行；
 * 角色行在本类里按编号顺序加行锁，避免授权判断和并发角色变更错位。
 */
final class OrgUserAuthorization
{
    public function __construct(
        private readonly Connection $connection,
        private readonly OrgScope $scopes,
    ) {
    }

    /** @return array<string, mixed> */
    public function lockUser(int $userId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, nickname, phone, email, avatar_file_id, dept_id, post_id, status, is_admin, is_super,'
            . ' must_change_password, last_login_time, create_time, password_changed_time'
            . ' FROM sand_system_user WHERE id = :id AND delete_time IS NULL' . $this->forUpdateClause(),
            ['id' => $userId],
        );
        if ($row === false) {
            throw OrgException::userNotFound();
        }

        return $row;
    }

    /**
     * 校验新用户即将拥有的角色和部门都不超过操作者边界。
     *
     * @param list<int> $roleIds
     */
    public function assertCreateWithinActor(array $roleIds, int $deptId, OrgActor $actor): void
    {
        $this->assertDeptVisible($deptId, $actor);
        if (!$actor->isSuper) {
            $this->assertRolesWithinActor($roleIds, $actor, $deptId);
            return;
        }
        $this->lockRoleRows($roleIds);
    }

    /**
     * 校验目标当前权限、变更后权限和前后部门都在操作者边界内。
     * nextRoleIds 为 null 表示角色不变；nextDeptId 为 null 表示部门不变。
     *
     * @param array<string, mixed> $target
     * @param list<int>|null $nextRoleIds
     */
    public function assertWriteWithinActor(array $target, OrgActor $actor, ?array $nextRoleIds = null, ?int $nextDeptId = null): void
    {
        $targetId = OrgSql::int($target['id'] ?? null);
        $currentDeptId = ($target['dept_id'] ?? null) === null ? null : OrgSql::int($target['dept_id']);
        $afterDeptId = $nextDeptId ?? $currentDeptId;
        if ($currentDeptId !== null) {
            $this->assertDeptVisible($currentDeptId, $actor);
        }
        if ($afterDeptId !== null) {
            $this->assertDeptVisible($afterDeptId, $actor);
        }
        $currentRoleIds = $this->roleIdsForUser($targetId);
        $afterRoleIds = $nextRoleIds === null ? $currentRoleIds : array_values(array_unique($nextRoleIds));
        if ($actor->isSuper) {
            $this->lockRoleRows(array_values(array_unique(array_merge($currentRoleIds, $afterRoleIds))));
            return;
        }
        $this->assertRolesWithinActor($currentRoleIds, $actor, $currentDeptId);
        $this->assertRolesWithinActor($afterRoleIds, $actor, $afterDeptId);
    }

    /** @return list<int> */
    public function roleIdsForUser(int $userId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT role_id FROM sand_system_user_role WHERE user_id = :user_id ORDER BY role_id',
            ['user_id' => $userId],
        );
        $ids = [];
        foreach ($rows as $row) {
            if (is_numeric($row)) {
                $ids[] = (int) $row;
            }
        }

        return array_values(array_unique($ids));
    }

    private function assertDeptVisible(?int $deptId, OrgActor $actor): void
    {
        if ($actor->isSuper) {
            return;
        }
        $deptIds = $this->scopes->actorDeptIds($actor);
        if ($deptIds === null) {
            return;
        }
        if ($deptId === null || !in_array($deptId, $deptIds, true)) {
            throw OrgException::denied();
        }
    }

    /**
     * 非超管不能持有或授出自己不具备的权限，也不能使用超出自己数据范围的角色。
     *
     * @param list<int> $roleIds
     */
    private function assertRolesWithinActor(array $roleIds, OrgActor $actor, ?int $targetDeptId): void
    {
        if ($roleIds === []) {
            return;
        }
        $roles = $this->lockRoleRows($roleIds);
        $roleIds = array_values(array_unique($roleIds));
        $in = implode(',', array_map('intval', $roleIds));
        $permissions = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT role_id, permission_code FROM sand_system_role_permission WHERE role_id IN (' . $in . ') ORDER BY role_id, permission_code',
        ) as $row) {
            $roleId = is_numeric($row['role_id'] ?? null) ? (int) $row['role_id'] : 0;
            $code = $row['permission_code'] ?? null;
            if ($roleId > 0 && is_string($code) && $code !== '') {
                $permissions[$roleId][] = $code;
            }
        }
        $customDeptIds = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT role_id, dept_id FROM sand_system_role_dept WHERE role_id IN (' . $in . ') ORDER BY role_id, dept_id',
        ) as $row) {
            $roleId = is_numeric($row['role_id'] ?? null) ? (int) $row['role_id'] : 0;
            $deptId = $row['dept_id'] ?? null;
            if ($roleId > 0 && is_numeric($deptId)) {
                $customDeptIds[$roleId][] = (int) $deptId;
            }
        }
        $actorDeptIds = $this->scopes->actorDeptIds($actor);
        foreach ($roles as $role) {
            if ($this->truthy($role['is_super'] ?? false)) {
                throw OrgException::denied();
            }
            $roleId = OrgSql::int($role['id'] ?? null);
            foreach ($permissions[$roleId] ?? [] as $permission) {
                if (!$actor->can($permission)) {
                    throw OrgException::denied();
                }
            }
            if ($actorDeptIds === null) {
                continue;
            }
            $scope = OrgSql::str($role['data_scope'] ?? 'self');
            if ($scope === 'all') {
                throw OrgException::denied();
            }
            if ($scope === 'custom') {
                foreach ($customDeptIds[$roleId] ?? [] as $deptId) {
                    if (!in_array($deptId, $actorDeptIds, true)) {
                        throw OrgException::denied();
                    }
                }
            }
            if ($scope === 'dept'
                && ($targetDeptId === null || !in_array($targetDeptId, $actorDeptIds, true))) {
                throw OrgException::denied();
            }
            if ($scope === 'dept_and_child') {
                if ($targetDeptId === null) {
                    throw OrgException::denied();
                }
                foreach ($this->scopes->deptAndChildren($targetDeptId) as $childDeptId) {
                    if (!in_array($childDeptId, $actorDeptIds, true)) {
                        throw OrgException::denied();
                    }
                }
            }
        }
    }

    /**
     * 按编号顺序锁角色行；空集合直接返回。
     *
     * @param list<int> $roleIds
     * @return list<array<string, mixed>>
     */
    private function lockRoleRows(array $roleIds): array
    {
        $roleIds = array_values(array_unique($roleIds));
        if ($roleIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $roleIds));
        $roles = $this->connection->fetchAllAssociative(
            'SELECT id, data_scope, is_super, status FROM sand_system_role'
            . ' WHERE id IN (' . $in . ') ORDER BY id' . $this->forUpdateClause(),
        );
        if (count($roles) !== count($roleIds)) {
            throw OrgException::roleNotFound();
        }

        return $roles;
    }

    private function forUpdateClause(): string
    {
        $platform = $this->connection->getDatabasePlatform();

        return $platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
