<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\PermissionRegistry;

/**
 * 全局审计读取（system:audit:global-read）的受限转授判定。
 * 保存权限、角色复制、删除替换与用户角色分配共用同一授权判断：
 * 操作人自己持有该权限或是超管才能让它落账，其余一律拒绝。
 */
final class AuditGrantPolicy
{
    private function __construct()
    {
    }

    /** 操作人是否有权转授全局审计读取：本人显式持有该权限，或超管隐含全量。 */
    public static function canDelegate(OrgActor $actor): bool
    {
        return $actor->can(PermissionRegistry::AUDIT_GLOBAL_READ);
    }

    /**
     * 给定角色集合里是否有任一角色携带全局审计读取授权（显式权限行或超管角色隐含全量）。
     *
     * @param list<int> $roleIds
     */
    public static function rolesCarryAuditRead(Connection $connection, array $roleIds): bool
    {
        $ids = array_values(array_unique(array_filter($roleIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return false;
        }
        $in = implode(',', $ids);
        $explicit = OrgSql::int($connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id IN (' . $in . ')'
            . ' AND permission_code = \'' . PermissionRegistry::AUDIT_GLOBAL_READ . '\'',
        ));
        if ($explicit > 0) {
            return true;
        }

        return OrgSql::int($connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE is_super AND id IN (' . $in . ')',
        )) > 0;
    }
}
