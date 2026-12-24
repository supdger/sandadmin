<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\PermissionRegistry;

/** 组织写权限边界：所有目标角色判定必须在持锁写事务内重新读取。 */
final class OrgAuthority
{
    /** @var list<string> */
    private const ADMIN_CODES = PermissionRegistry::ADMIN_CODES;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * 非超管只能写自己权限和数据范围覆盖得了的角色束；任何超管角色都拒绝。
     * current 与 proposed 都要过同一套检查，避免借“只是移除”改写更高权目标。
     *
     * @param list<int> $currentRoleIds
     * @param list<int> $proposedRoleIds
     */
    public function assertRoleIdsWithinActor(OrgActor $actor, array $currentRoleIds, array $proposedRoleIds): void
    {
        if ($actor->isSuper) {
            return;
        }
        $ids = array_values(array_unique(array_merge($currentRoleIds, $proposedRoleIds)));
        foreach ($ids as $roleId) {
            $definition = $this->roleDefinition($roleId);
            if ($definition !== null) {
                $this->assertDefinitionWithinActor($actor, $definition);
            }
        }
    }

    /**
     * 检查角色当前定义；保存权限时还要检查拟保存定义。
     *
     * @param list<string>|null $proposedCodes
     * @param list<int>|null $proposedDeptIds
     */
    public function assertRoleWriteWithinActor(
        OrgActor $actor,
        int $roleId,
        ?array $proposedCodes = null,
        ?string $proposedScope = null,
        ?array $proposedDeptIds = null,
    ): void {
        if ($actor->isSuper) {
            return;
        }
        $current = $this->roleDefinition($roleId);
        if ($current === null) {
            return;
        }
        $this->assertDefinitionWithinActor($actor, $current);
        if ($proposedCodes !== null && $proposedScope !== null && $proposedDeptIds !== null) {
            $this->assertDefinitionWithinActor($actor, [
                'is_super' => $current['is_super'],
                'permission_codes' => $proposedCodes,
                'data_scope' => $proposedScope,
                'dept_ids' => $proposedDeptIds,
            ]);
        }
    }

    /** @param list<int> $roleIds */
    public function roleIdsHighRisk(array $roleIds): bool
    {
        foreach (array_values(array_unique($roleIds)) as $roleId) {
            $definition = $this->roleDefinition($roleId);
            if ($definition !== null && $this->definitionHighRisk($definition)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $permissionCodes
     * @param list<int> $deptIds
     *
     * @return array{is_super: bool, permission_codes: list<string>, data_scope: string, dept_ids: list<int>}
     */
    public function proposedDefinition(bool $isSuper, array $permissionCodes, string $dataScope, array $deptIds): array
    {
        return [
            'is_super' => $isSuper,
            'permission_codes' => array_values(array_unique($permissionCodes)),
            'data_scope' => $dataScope,
            'dept_ids' => array_values(array_unique($deptIds)),
        ];
    }

    /** @param array{is_super: bool, permission_codes: list<string>, data_scope: string, dept_ids: list<int>} $definition */
    public function definitionHighRisk(array $definition): bool
    {
        if ($definition['is_super']) {
            return true;
        }
        foreach ($definition['permission_codes'] as $code) {
            if (in_array($code, self::ADMIN_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /** 高危组织写必须显式二次确认；缺少确认时给前端可识别的 SUDO_REQUIRED。 */
    public function assertConfirmed(bool $highRisk, mixed $confirm): void
    {
        if (!$highRisk || $confirm === true) {
            return;
        }

        throw OrgException::sudoRequired();
    }

    /** @return array{is_super: bool, permission_codes: list<string>, data_scope: string, dept_ids: list<int>}|null */
    private function roleDefinition(int $roleId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT is_super, data_scope FROM sand_system_role WHERE id = ?',
            [$roleId],
        );
        if (!is_array($row)) {
            return null;
        }
        $codes = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ?',
            [$roleId],
        ) as $code) {
            if (is_string($code)) {
                $codes[] = $code;
            }
        }
        $deptIds = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT dept_id FROM sand_system_role_dept WHERE role_id = ?',
            [$roleId],
        ) as $deptId) {
            if (is_numeric($deptId)) {
                $deptIds[] = (int) $deptId;
            }
        }
        $rawSuper = $row['is_super'] ?? false;

        return $this->proposedDefinition(
            $rawSuper === true || $rawSuper === 't' || $rawSuper === 1 || $rawSuper === '1',
            $codes,
            OrgSql::str($row['data_scope'] ?? 'self'),
            $deptIds,
        );
    }

    /** @param array{is_super: bool, permission_codes: list<string>, data_scope: string, dept_ids: list<int>} $definition */
    private function assertDefinitionWithinActor(OrgActor $actor, array $definition): void
    {
        if ($definition['is_super']) {
            throw OrgException::denied();
        }
        foreach ($definition['permission_codes'] as $code) {
            if (!in_array($code, $actor->permissions, true)) {
                throw OrgException::denied();
            }
        }
        if (!$this->scopeCovered($actor, $definition['data_scope'], $definition['dept_ids'])) {
            throw OrgException::denied();
        }
    }

    /** @param list<int> $targetDeptIds */
    private function scopeCovered(OrgActor $actor, string $targetScope, array $targetDeptIds): bool
    {
        $scopes = [];
        $customDeptIds = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT r.data_scope, rd.dept_id FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' LEFT JOIN sand_system_role_dept rd ON rd.role_id = r.id'
            . ' WHERE ur.user_id = ?',
            [$actor->userId],
        ) as $row) {
            $scope = OrgSql::str($row['data_scope'] ?? 'self');
            $scopes[$scope] = true;
            if ($scope === 'custom' && is_numeric($row['dept_id'] ?? null)) {
                $customDeptIds[(int) $row['dept_id']] = true;
            }
        }
        if ($scopes === []) {
            // 单测里的合成非超管没有组织行时按最窄 self 授权；生产会话必有用户角色。
            $scopes = ['self' => true];
        }
        if (isset($scopes['all']) || $targetScope === 'self') {
            return true;
        }

        return match ($targetScope) {
            'dept_and_child' => isset($scopes['dept_and_child']),
            'dept' => isset($scopes['dept']) || isset($scopes['dept_and_child']),
            'custom' => isset($scopes['custom']) && $this->deptSubset($targetDeptIds, array_keys($customDeptIds)),
            default => false,
        };
    }

    /**
     * @param list<int> $target
     * @param list<int> $owned
     */
    private function deptSubset(array $target, array $owned): bool
    {
        $ownedMap = [];
        foreach ($owned as $deptId) {
            $ownedMap[$deptId] = true;
        }
        foreach ($target as $deptId) {
            if (!isset($ownedMap[$deptId])) {
                return false;
            }
        }

        return true;
    }
}
