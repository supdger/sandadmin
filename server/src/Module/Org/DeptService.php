<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\Exception\DeptNotEmptyException;
use Sandadmin\Module\Org\Exception\DeptStaleVersionException;
use Sandadmin\Module\Org\Exception\DeptNotFoundException;

/** 部门树的查询、改名、挪动和删除。删除非空仍走 DeptDeletion。 */
final class DeptService
{
    private ?SqlDialect $dialect = null;
    private readonly AuthzVersionService $versions;

    public function __construct(
        private readonly Connection $connection,
        private readonly DeptDeletion $deletion,
        private readonly OrgAudit $audit,
        private readonly OrgIdempotency $keys,
        ?AuthzVersionService $versions = null,
    ) {
        $this->versions = $versions ?? new AuthzVersionService($connection);
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }

    /**
     * @return array{items: list<array<string, mixed>>}
     */
    public function tree(?string $keyword, ?int $status): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT d.id, d.parent_id, d.name, d.leader_id, d.phone, d.sort, d.status, d.update_time, d.version,'
            . ' CASE WHEN u.id IS NULL OR u.delete_time IS NOT NULL THEN NULL ELSE u.nickname END AS leader_name,'
            . ' CASE WHEN u.id IS NULL OR u.delete_time IS NOT NULL THEN NULL'
            . '      WHEN u.status = 2 THEN \'disabled\' ELSE \'enabled\' END AS leader_status,'
            . ' (SELECT COUNT(*) FROM sand_system_user x WHERE x.dept_id = d.id AND x.delete_time IS NULL) AS user_count'
            . ' FROM sand_system_dept d'
            . ' LEFT JOIN sand_system_user u ON u.id = d.leader_id'
            . ' ORDER BY d.sort, d.id',
        );
        $nodes = [];
        foreach ($rows as $row) {
            $id = OrgSql::int($row['id'] ?? null);
            $nodes[$id] = $this->node($row);
        }
        if ($keyword !== null && $keyword !== '') {
            $nodes = $this->filterKeyword($nodes, $keyword);
        }
        if ($status !== null) {
            $kept = [];
            foreach ($nodes as $id => $node) {
                if (($node['status'] ?? '') === OrgSql::statusName($status)) {
                    $kept[$id] = $node;
                }
            }
            $nodes = $kept;
        }

        return ['items' => $this->nest($nodes)];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function create(array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?string $idempotencyKey = null): array
    {
        $draft = $this->draft($body);
        $this->assertParent($draft['parent_id']);
        $this->assertLeader($draft['leader_id']);
        try {
            return $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'dept.create', $body, function () use ($draft, $actor, $requestId, $ip, $device): array {
                $inserted = $this->dialect()->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_dept (parent_id, name, leader_id, phone, sort, status, created_by, updated_by)'
                    . ' VALUES (:parent_id, :name, :leader_id, :phone, :sort, :status, :by, :by)',
                    [
                        'parent_id' => $draft['parent_id'],
                        'name' => $draft['name'],
                        'leader_id' => $draft['leader_id'],
                        'phone' => $draft['phone'],
                        'sort' => $draft['sort'],
                        'status' => $draft['status'],
                        'by' => $actor->writerId(),
                    ],
                    'sand_system_dept',
                    ['id'],
                );
                $createdId = OrgSql::int($inserted['id'] ?? null);
                $this->audit->record($actor, 'dept', 'create', '添加了部门' . $draft['name'], 'dept', (string) $createdId, $draft['name'], $requestId, $ip, $device);

                return $this->one($createdId);
            });
        } catch (\Throwable $error) {
            OrgDbMap::map($error);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $before = $this->requireRow($id);
        $hasNewVersion = array_key_exists('version', $body) && $body['version'] !== null && $body['version'] !== '';
        $expectedVersion = $this->readExpectedVersion($body);
        $base = $hasNewVersion ? null : $this->readBaseVersion($body);
        $draft = $this->draft($body);
        $draft['status'] = OrgInput::keptStatus($body, OrgSql::int($before['status'] ?? 1));
        try {
            $this->connection->transactional(function () use ($id, $base, $expectedVersion, $draft, $actor, $requestId, $ip, $device): void {
                // 并发移动共用部门表行锁串行点；锁内重读父链后再防环、再算影响面，
                // 不能用事务外的旧树决定版本递增对象。
                $this->lockDeptRows();
                $locked = $this->connection->fetchAssociative('SELECT id, parent_id, name, status, version FROM sand_system_dept WHERE id = :id', ['id' => $id]);
                if ($locked === false) {
                    throw OrgException::deptNotFound();
                }
                if (OrgSql::int($locked['version'] ?? null) >= PHP_INT_MAX) {
                    throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_exhausted')]]);
                }
                if ($draft['parent_id'] === $id) {
                    throw OrgException::invalid(['parent_id' => ['不能把部门挪到它自己下面']]);
                }
                $currentParentId = ($locked['parent_id'] ?? null) === null ? null : OrgSql::int($locked['parent_id']);
                $moveChangesTree = $currentParentId !== $draft['parent_id'];
                $this->assertParent($draft['parent_id']);
                $this->assertNotDescendant($id, $draft['parent_id']);
                $this->assertLeader($draft['leader_id']);
                $scopeDeptIds = $moveChangesTree
                    ? array_merge($this->deptAndAncestors($id), $this->deptAndAncestors($currentParentId), $this->deptAndAncestors($draft['parent_id']))
                    : [];
                $sql = 'UPDATE sand_system_dept SET parent_id = :parent_id, name = :name, leader_id = :leader_id,'
                    . ' phone = :phone, sort = :sort, status = :status, updated_by = :by, update_time = CURRENT_TIMESTAMP, version = version + 1'
                    . ' WHERE id = :id';
                $params = [
                    'parent_id' => $draft['parent_id'],
                    'name' => $draft['name'],
                    'leader_id' => $draft['leader_id'],
                    'phone' => $draft['phone'],
                    'sort' => $draft['sort'],
                    'status' => $draft['status'],
                    'by' => $actor->writerId(),
                    'id' => $id,
                ];
                if ($expectedVersion !== null) {
                    $sql .= ' AND version = :expected_version';
                    $params['expected_version'] = $expectedVersion;
                } elseif ($base !== null) {
                    $sql .= ' AND update_time = :base_version';
                    $params['base_version'] = $base;
                }
                $affected = $this->connection->executeStatement($sql, $params);
                if ($affected !== 1) {
                    throw OrgException::stale();
                }
                if ($moveChangesTree) {
                    $this->versions->bumpDeptTreeUsers($scopeDeptIds, AuthzVersionService::CAUSE_DATA_SCOPE_CHANGED);
                }
                $this->audit->record(
                    $actor,
                    'dept',
                    'update',
                    '保存了部门' . $draft['name'],
                    'dept',
                    (string) $id,
                    $draft['name'],
                    $requestId,
                    $ip,
                    $device,
                    ['name' => ['before' => OrgSql::str($locked['name'] ?? null), 'after' => $draft['name']]],
                );
            });
        } catch (\Throwable $error) {
            OrgDbMap::map($error);
        }

        return $this->one($id);
    }

    /**
     * @param (\Closure(int): void)|null $afterVersionRead 首次取得预检版本后、返回前触发的同步钩子（仅用于双连接并发交错测试）
     * @return array{user_count: int, child_count: int, affected_roles: list<array{id: string, name: string}>, version: string}
     */
    public function deleteCheck(int $id, ?\Closure $afterVersionRead = null): array
    {
        try {
            $check = $this->deletion->check($id, $afterVersionRead);
        } catch (DeptNotFoundException) {
            throw OrgException::deptNotFound();
        }
        $roles = [];
        foreach ($check->affectedRoles as $role) {
            $roles[] = ['id' => (string) $role['id'], 'name' => $role['name']];
        }

        return [
            'user_count' => $check->userCount,
            'child_count' => $check->childCount,
            'affected_roles' => $roles,
            'version' => (string) $check->version,
        ];
    }

    public function remove(int $id, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?int $expectedVersion = null): void
    {
        if ($expectedVersion === null && $this->requiresDeptVersion()) {
            throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_required')]]);
        }
        $row = $this->requireRow($id);
        $name = OrgSql::str($row['name'] ?? null);
        try {
            $this->deletion->delete($id, $expectedVersion);
        } catch (DeptStaleVersionException) {
            throw OrgException::stale();
        } catch (DeptNotFoundException) {
            throw OrgException::deptNotFound();
        } catch (DeptNotEmptyException $error) {
            throw OrgException::deptNotEmpty($error->getMessage());
        }
        $this->audit->record($actor, 'dept', 'delete', '删除了部门' . $name, 'dept', (string) $id, $name, $requestId, $ip, $device);
    }

    /**
     * @return array{items: list<array<string, mixed>>}
     */
    public function options(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, parent_id, name, sort FROM sand_system_dept WHERE status = 1 ORDER BY sort, id',
        );
        $items = [];
        foreach ($rows as $row) {
            $parent = $row['parent_id'] ?? null;
            $items[] = [
                'id' => (string) OrgSql::int($row['id'] ?? null),
                'parent_id' => $parent === null ? null : (string) OrgSql::int($parent),
                'name' => OrgSql::str($row['name'] ?? null),
                'sort' => OrgSql::int($row['sort'] ?? 0),
            ];
        }

        return ['items' => $items];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{parent_id: ?int, name: string, leader_id: ?int, phone: ?string, sort: int, status: int}
     */
    private function draft(array $body): array
    {
        $name = OrgInput::requiredText($body, 'name');
        if (mb_strlen($name) > 30) {
            throw OrgException::invalid(['name' => ['部门名称最多 30 个字']]);
        }
        $phone = OrgInput::optionalText($body, 'phone');
        if ($phone !== null && mb_strlen($phone) > 20) {
            throw OrgException::invalid(['phone' => ['联系电话太长了']]);
        }

        return [
            'parent_id' => OrgInput::optionalId($body, 'parent_id'),
            'name' => $name,
            'leader_id' => OrgInput::optionalId($body, 'leader_id'),
            'phone' => $phone,
            'sort' => OrgInput::sort($body),
            'status' => OrgInput::status($body, 1),
        ];
    }

    /**
     * base_version 是该行 update_time 的原样回传，解析不出来的按版本不匹配处理。
     * 归一成当前库接受的时间字面量（PG 带时区、MySQL 归一 UTC），交给 UPDATE 的 WHERE 做原子比较。
     *
     * @param array<string, mixed> $body
     */
    private function readBaseVersion(array $body): string
    {
        if (!array_key_exists('base_version', $body) || $body['base_version'] === null || $body['base_version'] === '') {
            throw OrgException::stale();
        }
        $raw = $body['base_version'];
        if (!is_string($raw)) {
            throw OrgException::stale();
        }
        try {
            $at = new \DateTimeImmutable($raw);
        } catch (\Exception) {
            throw OrgException::stale();
        }

        return $this->dialect()->formatTime($at);
    }

    /** 部门移动属于树结构写；固定顺序锁全表行，保证并发父链判断看到同一结构快照。 */
    private function lockDeptRows(): void
    {
        $forUpdate = stripos($this->connection->getDriver()::class, 'sqlite') === false ? ' FOR UPDATE' : '';
        $this->connection->fetchFirstColumn('SELECT id FROM sand_system_dept ORDER BY id' . $forUpdate);
    }

    /**
     * version 是严格十进制字符串；新旧字段同时出现时只采用 version。
     * 兼容窗内没有 version 才接受旧 base_version，DB_REQUIRE_DEPT_VERSION=true 时新版字段缺失按 422 拒绝。
     *
     * @param array<string, mixed> $body
     */
    private function readExpectedVersion(array $body): ?int
    {
        $strict = $this->requiresDeptVersion();
        if (!array_key_exists('version', $body) || $body['version'] === null || $body['version'] === '') {
            if ($strict) {
                throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_required')]]);
            }
            return null;
        }
        $raw = $body['version'];
        if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,18}$/', $raw) !== 1) {
            throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_format_invalid')]]);
        }
        if (strlen($raw) > 19 || (strlen($raw) === 19 && strcmp($raw, '9223372036854775807') > 0)) {
            throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_range_invalid')]]);
        }

        return (int) $raw;
    }

    private function requiresDeptVersion(): bool
    {
        $value = function_exists('env') ? env('DB_REQUIRE_DEPT_VERSION', 'false') : getenv('DB_REQUIRE_DEPT_VERSION');

        $text = is_scalar($value) ? (string) $value : 'false';

        return in_array(strtolower($text), ['1', 'true', 'yes', 'on'], true);
    }

    private function assertParent(?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }
        $count = OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_dept WHERE id = ?', [$parentId]));
        if ($count !== 1) {
            throw OrgException::deptNotFound();
        }
    }

    private function assertLeader(?int $leaderId): void
    {
        if ($leaderId === null) {
            return;
        }
        $count = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE id = ? AND delete_time IS NULL',
            [$leaderId],
        ));
        if ($count !== 1) {
            throw OrgException::userNotFound();
        }
    }

    private function assertNotDescendant(int $id, ?int $parentId): void
    {
        $current = $parentId;
        $guard = 0;
        while ($current !== null && $guard < 32) {
            if ($current === $id) {
                throw OrgException::invalid(['parent_id' => ['不能把部门挪到它自己的下级部门里']]);
            }
            $parent = $this->connection->fetchOne('SELECT parent_id FROM sand_system_dept WHERE id = ?', [$current]);
            $current = $parent === null || $parent === false ? null : OrgSql::int($parent);
            if ($current === 0) {
                $current = null;
            }
            $guard++;
        }
    }

    /**
     * 取部门自身及全部祖先。UNION 去重可让异常成环的向上链收敛；
     * 部门不存在时返回空数组，由上层自然形成零影响面。
     *
     * @return list<int>
     */
    private function deptAndAncestors(?int $deptId): array
    {
        if ($deptId === null || $deptId <= 0) {
            return [];
        }
        $ids = [];
        foreach ($this->connection->iterateColumn(
            'WITH RECURSIVE chain AS ('
            . ' SELECT id, parent_id FROM sand_system_dept WHERE id = :id'
            . ' UNION SELECT d.id, d.parent_id FROM sand_system_dept d JOIN chain c ON d.id = c.parent_id'
            . ') SELECT id FROM chain',
            ['id' => $deptId],
        ) as $id) {
            if (is_numeric($id) && (int) $id > 0 && !in_array((int) $id, $ids, true)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function requireRow(int $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT id, parent_id, name, status FROM sand_system_dept WHERE id = ?', [$id]);
        if ($row === false) {
            throw OrgException::deptNotFound();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function one(int $id): array
    {
        $tree = $this->tree(null, null);
        $found = $this->findNode($tree['items'], $id);
        if ($found === null) {
            throw OrgException::deptNotFound();
        }

        return $found;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>|null
     */
    private function findNode(array $items, int $id): ?array
    {
        foreach ($items as $item) {
            if (($item['id'] ?? '') === (string) $id) {
                return $item;
            }
            $children = $item['children'] ?? [];
            if (is_array($children)) {
                $childRows = [];
                foreach ($children as $child) {
                    if (!is_array($child)) {
                        continue;
                    }
                    $row = [];
                    foreach ($child as $key => $value) {
                        if (is_string($key)) {
                            $row[$key] = $value;
                        }
                    }
                    $childRows[] = $row;
                }
                $hit = $this->findNode($childRows, $id);
                if ($hit !== null) {
                    return $hit;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function node(array $row): array
    {
        $parent = $row['parent_id'] ?? null;
        $leader = $row['leader_id'] ?? null;
        $leaderStatus = $row['leader_status'] ?? null;

        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'parent_id' => $parent === null ? null : (string) OrgSql::int($parent),
            'name' => OrgSql::str($row['name'] ?? null),
            'leader_id' => $leader === null ? null : (string) OrgSql::int($leader),
            'leader_name' => ($row['leader_name'] ?? null) === null ? null : OrgSql::str($row['leader_name']),
            'leader_avatar' => null,
            'leader_status' => is_string($leaderStatus) ? $leaderStatus : null,
            'phone' => ($row['phone'] ?? null) === null ? null : OrgSql::str($row['phone']),
            'sort' => OrgSql::int($row['sort'] ?? 0),
            'status' => OrgSql::statusName(OrgSql::int($row['status'] ?? 1)),
            'user_count' => OrgSql::int($row['user_count'] ?? 0),
            'version' => (string) OrgSql::int($row['version'] ?? 1),
            'update_time' => OrgSql::time($row['update_time'] ?? null) ?? '',
            'children' => [],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     *
     * @return array<int, array<string, mixed>>
     */
    private function filterKeyword(array $nodes, string $keyword): array
    {
        $keep = [];
        foreach ($nodes as $id => $node) {
            if (is_string($node['name'] ?? null) && mb_stripos($node['name'], $keyword) !== false) {
                $keep[$id] = true;
                $parentText = $node['parent_id'] ?? null;
                $parentId = is_string($parentText) ? (int) $parentText : 0;
                $guard = 0;
                while ($parentId > 0 && isset($nodes[$parentId]) && $guard < 32) {
                    $keep[$parentId] = true;
                    $up = $nodes[$parentId]['parent_id'] ?? null;
                    $parentId = is_string($up) ? (int) $up : 0;
                    $guard++;
                }
            }
        }
        $filtered = [];
        foreach ($keep as $id => $_) {
            if (isset($nodes[$id])) {
                $filtered[$id] = $nodes[$id];
            }
        }

        return $filtered;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     *
     * @return list<array<string, mixed>>
     */
    private function nest(array $nodes): array
    {
        $childrenOf = [];
        foreach ($nodes as $id => $node) {
            $parentText = $node['parent_id'] ?? null;
            $parentId = is_string($parentText) && isset($nodes[(int) $parentText]) ? (int) $parentText : 0;
            $childrenOf[$parentId][] = $id;
        }
        $build = function (int $parentId) use (&$build, $nodes, $childrenOf): array {
            $list = [];
            foreach ($childrenOf[$parentId] ?? [] as $childId) {
                $node = $nodes[$childId];
                $node['children'] = $build($childId);
                $list[] = $node;
            }

            return $list;
        };

        return $build(0);
    }
}
