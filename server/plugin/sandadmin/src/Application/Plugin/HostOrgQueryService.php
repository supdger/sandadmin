<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface;
use Sandadmin\Domain\Plugin\PluginTrustedIdentityInterface;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;

/** 宿主受控组织统计查询服务：仅返回聚合计数与当前操作人角色摘要，不返回成员明细。 */
final readonly class HostOrgQueryService implements HostOrgStatsQueryInterface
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
    public function summary(PluginTrustedIdentityInterface $identity, int $orgId = SingleOrgContext::DEFAULT_ORG_ID): array
    {
        $identity = $this->trustedIdentity($identity);
        if ($orgId !== SingleOrgContext::DEFAULT_ORG_ID || $identity->orgId() !== SingleOrgContext::DEFAULT_ORG_ID) {
            throw new ConnectionAccessException('single-org host rejects external org id');
        }
        $actorId = is_numeric($identity->actorId()) ? (int) $identity->actorId() : 0;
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
            'org_id' => (string) SingleOrgContext::DEFAULT_ORG_ID,
            'active_user_count' => is_numeric($users) ? (int) $users : 0,
            'active_role_count' => is_numeric($roles) ? (int) $roles : 0,
            'actor_role_count' => is_numeric($bindings) ? (int) $bindings : 0,
            'actor_roles' => $items,
        ];
    }
    private function trustedIdentity(PluginTrustedIdentityInterface $identity): PluginConnectionIdentity
    {
        if (!$identity instanceof PluginConnectionIdentity || !$identity->isCurrentExecution() || !$identity->isExecutable()) {
            throw new ConnectionAccessException('org stats require a current kernel-issued execution identity');
        }

        return $identity;
    }

}
