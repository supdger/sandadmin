<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Plugin\HostOrgQueryInterface;

/** 宿主受控组织统计查询服务：仅返回聚合计数与当前操作人角色摘要，不返回成员明细。 */
final readonly class HostOrgQueryService implements HostOrgQueryInterface
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array{
     *     org_id: string,
     *     active_user_count: int,
     *     active_role_count: int,
     *     actor_role_count: int,
     *     actor_roles: list<array{id: string, name: string, code: string}>
     * }
     */
    public function summary(int $orgId, int $actorId): array
    {
        $users = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE delete_time IS NULL AND status = :status',
            ['status' => 1],
        );
        $roles = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE status = :status',
            ['status' => 1],
        );
        $bindings = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = :actor',
            ['actor' => $actorId],
        );
        $actorRoles = $this->connection->fetchAllAssociative(
            'SELECT r.id, r.name, r.code FROM sand_system_user_role ur'
            . ' INNER JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = :actor ORDER BY r.id ASC LIMIT 10',
            ['actor' => $actorId],
        );
        $items = [];
        foreach ($actorRoles as $row) {
            $items[] = [
                'id' => is_numeric($row['id'] ?? null) ? (string) $row['id'] : '',
                'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
                'code' => is_string($row['code'] ?? null) ? $row['code'] : '',
            ];
        }

        return [
            'org_id' => (string) $orgId,
            'active_user_count' => is_numeric($users) ? (int) $users : 0,
            'active_role_count' => is_numeric($roles) ? (int) $roles : 0,
            'actor_role_count' => is_numeric($bindings) ? (int) $bindings : 0,
            'actor_roles' => $items,
        ];
    }
}
