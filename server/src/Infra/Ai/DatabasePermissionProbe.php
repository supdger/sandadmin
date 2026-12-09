<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiPermissionProbe;
use Sandadmin\Domain\Tenancy\SingleOrgContext;

/**
 * 当前单组织宿主的权限探针：组织号必须等于本部署组织号，操作人必须是未删除启用用户；
 * is_super 放行，否则查用户角色拥有的精确权限码。多组织会员表落地前不放宽组织判断。
 */
final readonly class DatabasePermissionProbe implements AiPermissionProbe
{
    public function __construct(
        private Connection $connection,
        private int $homeOrgId = SingleOrgContext::DEFAULT_ORG_ID,
    ) {
        if ($homeOrgId < 1) {
            throw new \InvalidArgumentException('本部署组织号必须是正整数');
        }
    }

    public function inOrg(int $orgId, int $actorId): bool
    {
        return $orgId === $this->homeOrgId && $this->activeActor($actorId) !== null;
    }

    public function hasPermission(int $orgId, int $actorId, string $permission): bool
    {
        $actor = $orgId === $this->homeOrgId ? $this->activeActor($actorId) : null;
        if ($actor === null) {
            return false;
        }
        if ($actor['super']) {
            return true;
        }
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission rp'
            . ' JOIN sand_system_user_role ur ON ur.role_id = rp.role_id'
            . ' JOIN sand_system_role ro ON ro.id = rp.role_id'
            . ' WHERE ur.user_id = :actor AND rp.permission_code = :permission AND ro.status = 1',
            ['actor' => $actorId, 'permission' => $permission],
        );

        return is_numeric($count) && (int) $count > 0;
    }

    /** @return array{super: bool}|null */
    private function activeActor(int $actorId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT is_super, status FROM sand_system_user WHERE id = :actor AND delete_time IS NULL',
            ['actor' => $actorId],
        );
        if ($row === false) {
            return null;
        }
        $status = $row['status'] ?? null;
        if (!is_numeric($status) || (int) $status !== 1) {
            return null;
        }
        $super = $row['is_super'] ?? false;

        return ['super' => $super === true || $super === 1 || $super === '1' || $super === 't'];
    }
}
