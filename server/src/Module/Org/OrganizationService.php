<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Tenancy\DbalOrgMembershipStore;

/** 平台组织控制面 CRUD 与当前用户组织切换校验。 */
final class OrganizationService
{
    private readonly DbalOrgMembershipStore $memberships;

    public function __construct(private readonly Connection $connection)
    {
        $this->memberships = new DbalOrgMembershipStore($connection);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function search(array $query): array
    {
        [$page, $pageSize] = $this->page($query);
        $where = ['delete_time IS NULL'];
        $params = [];
        $keyword = is_string($query['keyword'] ?? null) ? trim($query['keyword']) : '';
        if ($keyword !== '') {
            $dialect = SqlDialect::fromConnection($this->connection);
            $where[] = $dialect->likeInsensitive('name', ':keyword');
            $params['keyword'] = '%' . $dialect->escapeLike($keyword) . '%';
        }
        if (($query['status'] ?? null) === 'enabled') {
            $where[] = 'status = 1';
        } elseif (($query['status'] ?? null) === 'disabled') {
            $where[] = 'status = 2';
        }
        $condition = implode(' AND ', $where);
        $total = OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_org WHERE ' . $condition, $params));
        $params['lim'] = $pageSize;
        $params['off'] = ($page - 1) * $pageSize;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, org_key, name, status, create_time, update_time, 0 AS member_count FROM sand_system_org WHERE ' . $condition . ' ORDER BY id LIMIT :lim OFFSET :off',
            $params,
            ['lim' => ParameterType::INTEGER, 'off' => ParameterType::INTEGER],
        );
        $orgIds = [];
        foreach ($rows as $row) {
            $orgId = OrgSql::int($row['id'] ?? null);
            if ($orgId > 0) {
                $orgIds[] = $orgId;
            }
        }
        $counts = $this->memberships->activeCounts($orgIds);
        $items = [];
        foreach ($rows as $row) {
            $row['member_count'] = $counts[OrgSql::int($row['id'] ?? null)] ?? 0;
            $items[] = $this->present($row);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function create(array $body, int $creatorUserId): array
    {
        $name = $this->name($body);
        $userIds = $this->userIds($body);
        if (!in_array($creatorUserId, $userIds, true)) {
            $userIds[] = $creatorUserId;
        }
        $userIds = array_values(array_unique($userIds));
        $this->assertUsers($userIds);
        return $this->connection->transactional(function () use ($name, $userIds): array {
            $inserted = SqlDialect::fromConnection($this->connection)->insertAndReturn(
                $this->connection,
                'INSERT INTO sand_system_org (org_key, name, status) VALUES (:org_key, :name, 1)',
                ['org_key' => 'orgtmp_' . bin2hex(random_bytes(8)), 'name' => $name],
                'sand_system_org',
                ['id'],
            );
            $orgId = OrgSql::int($inserted['id'] ?? null);
            $this->connection->executeStatement('UPDATE sand_system_org SET org_key = ? WHERE id = ?', ['org_' . $orgId, $orgId]);
            foreach ($userIds as $userId) {
                $this->memberships->addMember($orgId, $userId);
            }

            return $this->show($orgId);
        });
    }

    /** @return array<string, mixed> */
    public function show(int $orgId): array
    {
        $row = $this->requireOrg($orgId);
        $row['member_count'] = $this->memberships->activeCounts([$orgId])[$orgId] ?? 0;

        return $this->present($row);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function update(int $orgId, array $body): array
    {
        $before = $this->requireOrg($orgId);
        if (($before['org_key'] ?? null) === 'default' && OrgInput::status($body, OrgSql::int($before['status'] ?? 1)) === 2) {
            throw OrgException::denied();
        }
        $base = $this->baseVersion($body);
        $name = $this->name($body);
        $status = OrgInput::status($body, OrgSql::int($before['status'] ?? 1));
        $updated = $this->connection->executeStatement(
            'UPDATE sand_system_org SET name = :name, status = :status, update_time = CURRENT_TIMESTAMP WHERE id = :id AND delete_time IS NULL AND update_time = :base_version',
            ['name' => $name, 'status' => $status, 'id' => $orgId, 'base_version' => $base],
        );
        if ($updated !== 1) {
            throw OrgException::stale();
        }

        return $this->show($orgId);
    }

    public function remove(int $orgId): void
    {
        $row = $this->requireOrg($orgId);
        if (($row['org_key'] ?? null) === 'default') {
            throw OrgException::denied();
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_org SET delete_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE id = ? AND delete_time IS NULL',
            [$orgId],
        );
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int} */
    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function members(int $orgId, array $query): array
    {
        $this->requireOrg($orgId);
        [$page, $pageSize] = $this->page($query);
        $result = $this->memberships->membersForOrg($orgId, $page, $pageSize);

        return ['items' => $result['items'], 'total' => $result['total'], 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function addMember(int $orgId, array $body): array
    {
        $org = $this->requireOrg($orgId);
        if (OrgSql::int($org['status'] ?? 2) !== 1) {
            throw OrgException::denied();
        }
        $userId = OrgInput::requiredId($body, 'user_id');
        $this->assertUsers([$userId]);
        $this->connection->transactional(function () use ($orgId, $userId): void {
            $this->memberships->addMember($orgId, $userId);
        });

        return $this->members($orgId, ['page' => 1, 'page_size' => 100]);
    }

    public function removeMember(int $orgId, int $userId): void
    {
        $this->requireOrg($orgId);
        if ($userId < 1) {
            throw OrgException::invalid(['user_id' => [ErrorText::detail('field_invalid')]]);
        }
        $this->connection->transactional(function () use ($orgId, $userId): void {
            $this->memberships->removeMember($orgId, $userId);
        });
    }

    /** @return array<string, mixed> */
    public function switchableOrg(int $userId, int $orgId): array
    {
        foreach ($this->memberships->memberships($userId) as $membership) {
            if ($membership['org_id'] === $orgId && $membership['member_status'] === 1) {
                if ($membership['org_status'] !== 1) {
                    throw OrgException::denied();
                }

                return [
                    'current_org_id' => (string) $membership['org_id'],
                    'org_key' => $membership['org_key'],
                    'org_name' => $membership['org_name'],
                    'is_default' => $membership['is_default'],
                ];
            }
        }

        throw OrgException::denied();
    }

    /** @return array<string, mixed> */
    private function requireOrg(int $orgId): array
    {
        if ($orgId < 1) {
            throw OrgException::invalid(['org_id' => [ErrorText::detail('field_invalid')]]);
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, org_key, name, status, create_time, update_time, 0 AS member_count FROM sand_system_org WHERE id = ? AND delete_time IS NULL',
            [$orgId],
        );
        if (!is_array($row)) {
            throw OrgException::roleNotFound();
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'org_key' => OrgSql::str($row['org_key'] ?? null),
            'name' => OrgSql::str($row['name'] ?? null),
            'status' => OrgSql::statusName(OrgSql::int($row['status'] ?? 2)),
            'member_count' => OrgSql::int($row['member_count'] ?? 0),
            'create_time' => OrgSql::time($row['create_time'] ?? null),
            'update_time' => OrgSql::time($row['update_time'] ?? null),
        ];
    }

    /** @param array<string, mixed> $body */
    private function name(array $body): string
    {
        $name = OrgInput::requiredText($body, 'name');
        if (mb_strlen($name) > 64) {
            throw OrgException::invalid(['name' => [ErrorText::detail('field_invalid')]]);
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $body
     * @return list<int>
     */
    private function userIds(array $body): array
    {
        $ids = OrgInput::idList($body, 'user_ids', false);
        if ($ids === []) {
            return [];
        }

        return array_values(array_unique($ids));
    }

    /** @param list<int> $userIds */
    private function assertUsers(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $count = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE id IN (:ids) AND delete_time IS NULL',
            ['ids' => $userIds],
            ['ids' => ArrayParameterType::INTEGER],
        ));
        if ($count !== count($userIds)) {
            throw OrgException::userNotFound();
        }
    }

    /** @param array<string, mixed> $body */
    private function baseVersion(array $body): string
    {
        $raw = $body['base_version'] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            throw OrgException::stale();
        }
        try {
            $at = new \DateTimeImmutable($raw);
        } catch (\Exception) {
            throw OrgException::stale();
        }

        return SqlDialect::fromConnection($this->connection)->formatTime($at);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{int, int}
     */
    private function page(array $query): array
    {
        $page = is_numeric($query['page'] ?? null) ? max(1, (int) $query['page']) : 1;
        $size = is_numeric($query['page_size'] ?? null) ? (int) $query['page_size'] : 20;
        if ($size < 1 || $size > 100) {
            throw OrgException::invalid(['page_size' => [ErrorText::detail('field_invalid')]]);
        }

        return [$page, $size];
    }
}
