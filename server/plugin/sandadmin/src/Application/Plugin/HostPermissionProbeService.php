<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Plugin\HostPermissionProbeInterface;
use Sandadmin\Domain\Tenancy\SingleOrgContext;

/**
 * 宿主受控权限探针服务：替代插件直接查询用户/角色/权限关联表。
 * 组织号必须匹配本部署组织号，操作人必须为未删除、启用且无需强制改密状态。
 */
final readonly class HostPermissionProbeService implements HostPermissionProbeInterface
{
    public function __construct(
        private Connection $connection,
        private int $homeOrgId = SingleOrgContext::DEFAULT_ORG_ID,
    ) {
        if ($homeOrgId < 1) {
            throw new \InvalidArgumentException('home org id must be a positive integer');
        }
    }

    public function inOrg(int $orgId, int $actorId): bool
    {
        return $orgId === $this->homeOrgId && $this->activeActor($actorId) !== null;
    }

    public function hasPermission(int $orgId, int $actorId, string $permission): bool
    {
        if ($permission === '') {
            return false;
        }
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

    public function authzVersion(int $actorId): ?int
    {
        if ($actorId < 1) {
            return null;
        }
        $value = $this->connection->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = :id AND delete_time IS NULL AND status = 1',
            ['id' => $actorId],
        );

        return is_numeric($value) ? (int) $value : null;
    }

    /** @return array{super: bool}|null */
    private function activeActor(int $actorId): ?array
    {
        if ($actorId < 1) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT is_super, status, must_change_password FROM sand_system_user'
            . ' WHERE id = :actor AND delete_time IS NULL AND must_change_password = FALSE',
            ['actor' => $actorId],
        );
        if ($row === false) {
            return null;
        }
        $status = $row['status'] ?? null;
        if (!is_numeric($status) || (int) $status !== 1) {
            return null;
        }
        if (self::truthy($row['must_change_password'] ?? false)) {
            return null;
        }

        return ['super' => self::truthy($row['is_super'] ?? false)];
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
