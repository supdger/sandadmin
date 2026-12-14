<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * 组织成员控制面存储。成员表必须按用户读取全部组织，才能判断默认组织与越权；
 * 它是组织上下文自身的登记册，不是业务数据，PHPStan 组织隔离门禁只豁免本文件。
 */
final readonly class OrgMembershipStore
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<array{org_id: int, org_key: string, org_name: string, org_status: int, is_default: bool, member_status: int}>
     */
    public function memberships(int $userId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT o.id, o.code AS org_key, o.name, o.status AS org_status, m.is_default, m.status AS member_status FROM sand_system_org_member m INNER JOIN sand_system_org o ON o.id = m.org_id AND o.delete_time IS NULL WHERE m.user_id = ? ORDER BY m.is_default DESC, o.id',
            [$userId],
        );
        $out = [];
        foreach ($rows as $row) {
            $orgId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $orgKey = is_string($row['org_key'] ?? null) ? $row['org_key'] : '';
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            if ($orgId < 1 || $orgKey === '') {
                continue;
            }
            $out[] = [
                'org_id' => $orgId,
                'org_key' => $orgKey,
                'org_name' => $name,
                'org_status' => is_numeric($row['org_status'] ?? null) ? (int) $row['org_status'] : 2,
                'is_default' => $this->truthy($row['is_default'] ?? null),
                'member_status' => is_numeric($row['member_status'] ?? null) ? (int) $row['member_status'] : 2,
            ];
        }

        return $out;
    }

    public function addDefaultMember(int $userId): void
    {
        $orgId = $this->connection->fetchOne(
            "SELECT id FROM sand_system_org WHERE code = 'default' AND status = 1 AND delete_time IS NULL",
        );
        if (!is_numeric($orgId)) {
            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_org_member (org_id, user_id, is_default, status) VALUES (?, ?, ?, ?)',
            [(int) $orgId, $userId, true, 1],
        );
    }

    /** @return array{is_default: bool, status: int}|null */
    public function membership(int $orgId, int $userId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT is_default, status FROM sand_system_org_member WHERE org_id = ? AND user_id = ?',
            [$orgId, $userId],
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'is_default' => $this->truthy($row['is_default'] ?? null),
            'status' => is_numeric($row['status'] ?? null) ? (int) $row['status'] : 2,
        ];
    }

    public function addMember(int $orgId, int $userId): void
    {
        $existing = $this->membership($orgId, $userId);
        if ($existing !== null) {
            $this->connection->executeStatement(
                'UPDATE sand_system_org_member SET status = 1, update_time = CURRENT_TIMESTAMP WHERE org_id = ? AND user_id = ?',
                [$orgId, $userId],
            );

            return;
        }
        $activeCount = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_org_member WHERE user_id = ? AND status = 1',
            [$userId],
        );
        $default = !is_numeric($activeCount) || (int) $activeCount === 0;
        $this->connection->executeStatement(
            'INSERT INTO sand_system_org_member (org_id, user_id, is_default, status) VALUES (?, ?, ?, ?)',
            [$orgId, $userId, $this->booleanParam($default), 1],
        );
    }

    public function removeMember(int $orgId, int $userId): void
    {
        $existing = $this->membership($orgId, $userId);
        if ($existing === null) {
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM sand_system_org_member WHERE org_id = ? AND user_id = ?',
            [$orgId, $userId],
        );
        if (!$existing['is_default']) {
            return;
        }
        $next = $this->connection->fetchOne(
            'SELECT org_id FROM sand_system_org_member WHERE user_id = ? AND status = 1 ORDER BY org_id LIMIT 1',
            [$userId],
        );
        if (is_numeric($next)) {
            $this->connection->executeStatement(
                'UPDATE sand_system_org_member SET is_default = ?, update_time = CURRENT_TIMESTAMP WHERE org_id = ? AND user_id = ?',
                [$this->booleanParam(true), (int) $next, $userId],
            );
        }
    }

    /**
     * @param list<int> $orgIds
     * @return array<int, int>
     */
    public function activeCounts(array $orgIds): array
    {
        if ($orgIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT org_id, COUNT(*) FROM sand_system_org_member WHERE org_id IN (:ids) AND status = 1 GROUP BY org_id',
            ['ids' => $orgIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $counts = [];
        foreach ($rows as $orgId => $count) {
            if (is_numeric($orgId) && is_numeric($count)) {
                $counts[(int) $orgId] = (int) $count;
            }
        }

        return $counts;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function membersForOrg(int $orgId, int $page, int $pageSize): array
    {
        $total = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_org_member WHERE org_id = ? AND status = 1',
            [$orgId],
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.user_id, m.is_default, u.username, u.nickname, u.status AS user_status, d.name AS dept_name, m.create_time FROM sand_system_org_member m INNER JOIN sand_system_user u ON u.id = m.user_id AND u.delete_time IS NULL LEFT JOIN sand_system_dept d ON d.id = u.dept_id WHERE m.org_id = ? AND m.status = 1 ORDER BY m.is_default DESC, m.user_id LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
            [$orgId],
        );
        $items = [];
        foreach ($rows as $row) {
            $userId = is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : 0;
            if ($userId < 1) {
                continue;
            }
            $items[] = [
                'user_id' => (string) $userId,
                'username' => is_string($row['username'] ?? null) ? $row['username'] : null,
                'nickname' => is_string($row['nickname'] ?? null) ? $row['nickname'] : '',
                'dept_name' => is_string($row['dept_name'] ?? null) ? $row['dept_name'] : null,
                'status' => (is_numeric($row['user_status'] ?? null) ? (int) $row['user_status'] : 2) === 1 ? 'enabled' : 'disabled',
                'is_default' => $this->truthy($row['is_default'] ?? null),
                'create_time' => is_scalar($row['create_time'] ?? null) ? (string) $row['create_time'] : '',
            ];
        }

        return ['items' => $items, 'total' => is_numeric($total) ? (int) $total : 0];
    }

    private function booleanParam(bool $value): string|int
    {
        $driver = (string) ($this->connection->getParams()['driver'] ?? '');
        if (str_contains($driver, 'mysql')) {
            return $value ? 1 : 0;
        }

        return $value ? 'true' : 'false';
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
