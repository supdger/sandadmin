<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Auth\SudoService;

/** 角色、数据范围和权限码。系统角色拒绝改、停、删。 */
final class RoleService
{
    /** @var list<array{group_key: string, group_title: string, menu_key: string, title: string, actions: list<array{action: string, label: string}>}> */
    private const MENUS = PermissionRegistry::TREE;

    /** @var list<string> */
    private const SCOPES = ['all', 'dept_and_child', 'dept', 'self', 'custom'];

    private ?SqlDialect $dialect = null;

    private readonly OrgScope $scopes;

    private readonly OrgUserAuthorization $userAuthorization;

    private readonly SudoService $sudo;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrgAudit $audit,
        private readonly OrgIdempotency $keys,
        ?OrgScope $scopes = null,
        ?OrgUserAuthorization $userAuthorization = null,
        ?SudoService $sudo = null,
    ) {
        $this->scopes = $scopes ?? new OrgScope($connection);
        $this->userAuthorization = $userAuthorization ?? new OrgUserAuthorization($connection, $this->scopes);
        $this->sudo = $sudo ?? new SudoService($connection, $audit);
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function search(array $query): array
    {
        $page = $this->positiveQueryInt($query['page'] ?? null, 'page', 1, 1000000);
        $pageSize = $this->positiveQueryInt($query['page_size'] ?? null, 'page_size', 20, 100);
        $where = ['1=1'];
        $params = [];
        $rawKeyword = $query['keyword'] ?? null;
        if ($rawKeyword !== null && !is_string($rawKeyword)) {
            throw OrgException::invalid(['keyword' => [ErrorText::detail('query_keyword_invalid')]]);
        }
        $keyword = is_string($rawKeyword) ? trim($rawKeyword) : '';
        if (mb_strlen($keyword) > 64) {
            throw OrgException::invalid(['keyword' => [ErrorText::detail('query_keyword_max_64')]]);
        }
        if ($keyword !== '') {
            $dialect = $this->dialect();
            $where[] = $dialect->likeInsensitive('name', ':kw');
            $params['kw'] = '%' . $dialect->escapeLike($keyword) . '%';
        }
        if (($query['status'] ?? null) === 'enabled') {
            $where[] = 'status = 1';
        } elseif (($query['status'] ?? null) === 'disabled') {
            $where[] = 'status = 2';
        } elseif (($query['status'] ?? null) !== null && $query['status'] !== '') {
            throw OrgException::invalid(['status' => ['状态不正确']]);
        }
        $sqlWhere = implode(' AND ', $where);
        $total = OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_role WHERE ' . $sqlWhere, $params));
        $params['lim'] = $pageSize;
        $params['off'] = ($page - 1) * $pageSize;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name, remark, is_system, is_super, status, data_scope, update_time,'
            . ' (SELECT COUNT(*) FROM sand_system_user_role ur JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL WHERE ur.role_id = sand_system_role.id) AS user_count'
            . ' FROM sand_system_role WHERE ' . $sqlWhere . ' ORDER BY id LIMIT :lim OFFSET :off',
            $params,
            ['lim' => ParameterType::INTEGER, 'off' => ParameterType::INTEGER],
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->item($row);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function create(array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?string $idempotencyKey = null): array
    {
        $draft = $this->draft($body);
        try {
            return $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'role.create', $body, function () use ($draft, $actor, $requestId, $ip, $device): array {
                $inserted = $this->dialect()->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_role (name, code, remark, data_scope, status, created_by, updated_by)'
                    . ' VALUES (:name, :code, :remark, :scope, :status, :by, :by)',
                    [
                        'name' => $draft['name'],
                        'code' => 'role_' . bin2hex(random_bytes(8)),
                        'remark' => $draft['remark'],
                        'scope' => $actor->isSuper ? 'dept_and_child' : 'self',
                        'status' => $draft['status'],
                        'by' => $actor->writerId(),
                    ],
                    'sand_system_role',
                    ['id'],
                );
                $createdId = OrgSql::int($inserted['id'] ?? null);
                $this->audit->record($actor, 'role', 'create', '添加了角色' . $draft['name'], 'role', (string) $createdId, $draft['name'], $requestId, $ip, $device);

                return $this->show($createdId);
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
        $name = OrgSql::str($before['name'] ?? null);
        try {
            $this->withHolderLockOrder($id, function (array $holderRows) use ($id, $body, $actor, $before, $requestId, $ip, $device): void {
                $locked = $this->connection->fetchAssociative(
                    'SELECT id, is_system, is_super, status FROM sand_system_role WHERE id = :id FOR UPDATE',
                    ['id' => $id],
                );
                if (!is_array($locked)) {
                    throw OrgException::roleNotFound();
                }
                $this->assertWritable($locked);
                $this->assertCurrentHoldersLocked($id, $holderRows);
                (new OrgAuthority($this->connection))->assertRoleWriteWithin($actor, $id);
                $draft = $this->draft($body);
                $draft['status'] = OrgInput::keptStatus($body, OrgSql::int($locked['status'] ?? 1));
                $statusChanged = $draft['status'] !== OrgSql::int($locked['status'] ?? 1);
                if ($statusChanged) {
                    $this->sudo->assertActive($actor);
                }
                $this->connection->executeStatement(
                    'UPDATE sand_system_role SET name = :name, remark = :remark, status = :status, updated_by = :by, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                    ['name' => $draft['name'], 'remark' => $draft['remark'], 'status' => $draft['status'], 'by' => $actor->writerId(), 'id' => $id],
                );
                if ($statusChanged) {
                    $this->revokeHolderSessions($id);
                    $this->refreshHolderAdminFlags($id);
                }
                $this->audit->record(
                    $actor,
                    'role',
                    'update',
                    '保存了角色' . $draft['name'],
                    'role',
                    (string) $id,
                    $draft['name'],
                    $requestId,
                    $ip,
                    $device,
                    ['name' => ['before' => OrgSql::str($before['name'] ?? null), 'after' => $draft['name']]],
                );
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'update', 'role', (string) $id, $name, $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }

        return $this->show($id);
    }

    /** @return array<string, mixed> */
    public function show(int $id): array
    {
        return $this->item($this->requireRow($id));
    }

    /**
     * 还有人在用时必须带上替换角色。换角色和删除在同一个事务里。
     * 不再自动挑选编号最小的系统角色。
     *
     * @return array{moved_count: int, replacement_role_name: string|null}
     */
    public function remove(int $id, ?int $replacementRoleId, OrgActor $actor, string $requestId, ?string $ip, ?string $device, bool $confirmed = false): array
    {
        $row = $this->requireRow($id);
        $name = OrgSql::str($row['name'] ?? null);
        $moved = 0;
        $replacementName = null;
        try {
            $this->withHolderLockOrder($id, function (array $holderRows) use ($id, $replacementRoleId, $actor, $name, $requestId, $ip, $device, &$moved, &$replacementName): void {
                $moved = 0;
                $replacementName = null;
                $lockIds = [$id];
                if ($replacementRoleId !== null && $replacementRoleId > 0 && $replacementRoleId !== $id) {
                    $lockIds[] = $replacementRoleId;
                }
                $lockedRoles = $this->lockRoleRows($lockIds);
                $lockedRole = $lockedRoles[$id] ?? null;
                if ($lockedRole === null) {
                    throw OrgException::roleNotFound();
                }
                $this->assertWritable($lockedRole);
                $authority = new OrgAuthority($this->connection);
                $authority->assertRoleWriteWithin($actor, $id);
                $userIds = $this->assertCurrentHoldersLocked($id, $holderRows);
                $moved = count($userIds);
                if ($moved > 0) {
                    if ($replacementRoleId === null || $replacementRoleId <= 0) {
                        $reason = '还有 ' . $moved . ' 个人在用这个角色，先给他们换一个角色再删除';
                        throw OrgException::invalid(['replacement_role_id' => [$reason]], $reason);
                    }
                    if ($replacementRoleId === $id) {
                        throw OrgException::invalid(
                            ['replacement_role_id' => ['不能换成正在删除的这个角色']],
                            '不能换成正在删除的这个角色',
                        );
                    }
                    $replacement = $lockedRoles[$replacementRoleId] ?? null;
                    if ($replacement === null) {
                        throw OrgException::roleNotFound();
                    }
                    if (OrgSql::int($replacement['status'] ?? 1) !== 1) {
                        throw OrgException::invalid(
                            ['replacement_role_id' => [ErrorText::detail('role_replacement_disabled')]],
                            ErrorText::detail('role_replacement_disabled'),
                        );
                    }
                    $replacementName = OrgSql::str($replacement['name'] ?? null);
                    $replacementIsSuper = $this->truthy($replacement['is_super'] ?? false);
                    foreach ($userIds as $userId) {
                        $target = $holderRows[$userId] ?? null;
                        if ($target === null) {
                            throw new HolderSetChanged();
                        }
                        $nextRoleIds = [];
                        foreach ($this->userAuthorization->roleIdsForUser($userId) as $roleId) {
                            if ($roleId !== $id) {
                                $nextRoleIds[] = $roleId;
                            }
                        }
                        if (!in_array($replacementRoleId, $nextRoleIds, true)) {
                            $nextRoleIds[] = $replacementRoleId;
                        }
                        sort($nextRoleIds);
                        $deptId = ($target['dept_id'] ?? null) === null ? null : OrgSql::int($target['dept_id']);
                        $this->userAuthorization->assertWriteWithinActor($target, $actor, $nextRoleIds, $deptId);
                    }
                    if ($replacementIsSuper) {
                        $this->sudo->assertActive($actor);
                    }
                    $this->connection->executeStatement(
                        'INSERT INTO sand_system_user_role (user_id, role_id)'
                        . ' SELECT ur.user_id, :new_id FROM sand_system_user_role ur'
                        . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
                        . ' WHERE ur.role_id = :old_id'
                        . ' AND NOT EXISTS (SELECT 1 FROM sand_system_user_role held WHERE held.user_id = ur.user_id AND held.role_id = :new_id)',
                        ['new_id' => $replacementRoleId, 'old_id' => $id],
                    );
                    $this->revokeHolderSessions($id);
                }
                $this->connection->executeStatement('DELETE FROM sand_system_role WHERE id = ?', [$id]);
                $this->refreshAdminFlags($userIds);
                $detail = $replacementName === null ? '删除了角色' . $name : '删除了角色' . $name . '，' . $moved . '个人换成了' . $replacementName;
                $this->audit->record($actor, 'role', 'delete', $detail, 'role', (string) $id, $name, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'delete', 'role', (string) $id, $name, $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }

        return ['moved_count' => $moved, 'replacement_role_name' => $replacementName];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function copy(int $id, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?string $idempotencyKey = null): array
    {
        $source = $this->requireRow($id);
        $name = OrgInput::requiredText($body, 'name');
        if (mb_strlen($name) > 20) {
            throw OrgException::invalid(['name' => ['名称最多 20 个字']]);
        }
        try {
            return $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'role.copy.' . $id, $body, function () use ($id, $name, $actor, $requestId, $ip, $device): array {
                $this->lockActiveSuperUsers();
                $source = $this->connection->fetchAssociative(
                    'SELECT id, name, remark, data_scope, is_system, is_super, status FROM sand_system_role WHERE id = :id FOR UPDATE',
                    ['id' => $id],
                );
                if (!is_array($source)) {
                    throw OrgException::roleNotFound();
                }
                $this->assertCopyWithinActor($id, $source, $actor);
                $copiedRow = $this->dialect()->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_role (name, code, remark, data_scope, status, created_by, updated_by)'
                    . ' VALUES (:name, :code, :remark, :scope, 1, :by, :by)',
                    [
                        'name' => $name,
                        'code' => 'role_' . bin2hex(random_bytes(8)),
                        'remark' => $source['remark'] ?? null,
                        'scope' => OrgSql::str($source['data_scope'] ?? 'self'),
                        'by' => $actor->writerId(),
                    ],
                    'sand_system_role',
                    ['id'],
                );
                $created = OrgSql::int($copiedRow['id'] ?? null);
                $this->connection->executeStatement(
                    'INSERT INTO sand_system_role_permission (role_id, permission_code)'
                    . ' SELECT :new_id, permission_code FROM sand_system_role_permission WHERE role_id = :old_id',
                    ['new_id' => $created, 'old_id' => $id],
                );
                $this->connection->executeStatement(
                    'INSERT INTO sand_system_role_dept (role_id, dept_id)'
                    . ' SELECT :new_id, dept_id FROM sand_system_role_dept WHERE role_id = :old_id',
                    ['new_id' => $created, 'old_id' => $id],
                );
                $this->audit->record($actor, 'role', 'create', '复制了角色' . $name, 'role', (string) $created, $name, $requestId, $ip, $device);

                return $this->show($created);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'create', 'role', (string) $id, $name, $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }
    }

    public function setStatus(int $id, int $status, OrgActor $actor, string $requestId, ?string $ip, ?string $device, bool $confirmed = false): void
    {
        $row = $this->requireRow($id);
        $name = OrgSql::str($row['name'] ?? null);
        try {
            $this->withHolderLockOrder($id, function (array $holderRows) use ($id, $status, $actor, $name, $requestId, $ip, $device): void {
                $locked = $this->connection->fetchAssociative(
                    'SELECT id, is_system, is_super, status FROM sand_system_role WHERE id = :id FOR UPDATE',
                    ['id' => $id],
                );
                if (!is_array($locked)) {
                    throw OrgException::roleNotFound();
                }
                $this->assertWritable($locked);
                $this->assertCurrentHoldersLocked($id, $holderRows);
                (new OrgAuthority($this->connection))->assertRoleWriteWithin($actor, $id);
                $this->sudo->assertActive($actor);
                $statusChanged = $status !== OrgSql::int($locked['status'] ?? 1);
                $this->connection->executeStatement(
                    'UPDATE sand_system_role SET status = :status, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                    ['status' => $status, 'id' => $id],
                );
                if ($statusChanged) {
                    $this->revokeHolderSessions($id);
                    $this->refreshHolderAdminFlags($id);
                }
                $verb = $status === 2 ? '停用了角色' : '启用了角色';
                $this->audit->record($actor, 'role', 'update', $verb . $name, 'role', (string) $id, $name, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'update', 'role', (string) $id, $name, $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }
    }

    /** @return array<string, mixed> */
    public function permissions(int $id): array
    {
        $row = $this->requireRow($id);
        $codes = $this->connection->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$id],
        );
        $deptIds = $this->connection->fetchFirstColumn(
            'SELECT dept_id FROM sand_system_role_dept WHERE role_id = ? ORDER BY dept_id',
            [$id],
        );
        $permissionCodes = [];
        foreach ($codes as $code) {
            if (is_string($code)) {
                $permissionCodes[] = $code;
            }
        }
        $selectedDeptIds = [];
        foreach ($deptIds as $deptId) {
            $selectedDeptIds[] = (string) OrgSql::int($deptId);
        }
        $isSystem = ($row['is_system'] ?? null) === true || ($row['is_system'] ?? null) === 't' || ($row['is_system'] ?? null) === 1;
        $isSuper = ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 't' || ($row['is_super'] ?? null) === 1;

        return [
            'data_scope' => OrgSql::str($row['data_scope'] ?? 'self'),
            'dept_ids' => $selectedDeptIds,
            'permission_codes' => $permissionCodes,
            'user_count' => OrgSql::int($row['user_count'] ?? 0),
            'readonly' => $isSystem || $isSuper,
            'base_version' => OrgSql::int($row['authz_version'] ?? 1),
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{affected_users: int}
     */
    public function savePermissions(int $id, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $guardRow = $this->requireRoleGuardRow($id);
        $this->assertWritable($guardRow);
        $name = OrgSql::str($guardRow['name'] ?? null);
        $scope = OrgInput::requiredText($body, 'data_scope');
        if (!in_array($scope, self::SCOPES, true)) {
            throw OrgException::scopeInvalid();
        }
        $deptIds = OrgInput::idList($body, 'dept_ids', false);
        if (($scope === 'custom' || $scope === 'dept') && $deptIds === [] && $scope === 'custom') {
            throw OrgException::deptRequired();
        }
        if (!array_key_exists('base_version', $body)) {
            throw OrgException::invalid(['base_version' => ['缺少版本号']]);
        }
        $rawVersion = $body['base_version'];
        $baseVersion = is_numeric($rawVersion) ? (int) $rawVersion : -1;
        $submittedCodes = $this->submittedCodeList($body);
        $knownCodes = $this->knownPermissionCodes();
        $effectiveDeptIds = $scope === 'custom' ? $deptIds : [];
        $affected = 0;
        $overreach = false;
        try {
            $this->withHolderLockOrder($id, function (array $holderRows) use ($id, $scope, $effectiveDeptIds, $submittedCodes, $knownCodes, $baseVersion, $actor, $requestId, $ip, $device, &$affected, &$overreach): void {
                $lockedRoles = $this->lockRoleRows([$id]);
                $row = $lockedRoles[$id] ?? null;
                if ($row === null) {
                    throw OrgException::roleNotFound();
                }
                $this->assertWritable($row);
                $userIds = $this->assertCurrentHoldersLocked($id, $holderRows);
                $name = OrgSql::str($row['name'] ?? null);
                $existingCodes = $this->assignedPermissionCodes($id);
                $codes = $this->codeList($submittedCodes, $existingCodes, $knownCodes);
                if ($scope === 'custom') {
                    $this->assertDeptIdsExist($effectiveDeptIds);
                }
                foreach (array_values(array_unique(array_merge($existingCodes, $codes))) as $code) {
                    if (!$actor->can($code)) {
                        $overreach = true;
                        throw OrgException::denied();
                    }
                }
                $authority = new OrgAuthority($this->connection);
                $authority->assertRoleWriteWithin($actor, $id, $codes, $scope, $effectiveDeptIds);
                $this->guardSelfLockout($id, $codes, $actor);
                $this->sudo->assertActive($actor);
                $updated = $this->connection->executeStatement(
                    'UPDATE sand_system_role SET data_scope = :scope, authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = :id AND authz_version = :base_version',
                    ['scope' => $scope, 'id' => $id, 'base_version' => $baseVersion],
                );
                if ($updated !== 1) {
                    throw OrgException::stale();
                }
                $legacyCodes = [];
                foreach ($existingCodes as $code) {
                    if (!isset($knownCodes[$code]) && !in_array($code, PermissionRegistry::CODES, true)) {
                        $legacyCodes[] = $code;
                    }
                }
                $storedCodes = array_values(array_unique(array_merge($codes, $legacyCodes)));
                $this->connection->executeStatement('DELETE FROM sand_system_role_permission WHERE role_id = ?', [$id]);
                foreach ($storedCodes as $code) {
                    $this->connection->insert('sand_system_role_permission', ['role_id' => $id, 'permission_code' => $code]);
                }
                $this->connection->executeStatement('DELETE FROM sand_system_role_dept WHERE role_id = ?', [$id]);
                foreach ($effectiveDeptIds as $deptId) {
                    $this->connection->insert('sand_system_role_dept', ['role_id' => $id, 'dept_id' => $deptId]);
                }
                $this->revokeHolderSessions($id);
                $this->refreshHolderAdminFlags($id);
                $affected = count($userIds);
                $this->audit->record($actor, 'role', 'update', '保存了角色' . $name . '的权限', 'role', (string) $id, $name, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                if ($overreach) {
                    $this->audit->record(
                        $actor,
                        'role',
                        'update',
                        '拒绝了角色' . $name . '的越级权限保存',
                        'role',
                        (string) $id,
                        $name,
                        $requestId,
                        $ip,
                        $device,
                        null,
                        false,
                    );
                } else {
                    $this->recordDenied($error, $actor, 'update', 'role', (string) $id, $name, $requestId, $ip, $device);
                }
            }
            OrgDbMap::map($error);
        }

        return ['affected_users' => $affected];
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function permissionTree(): array
    {
        $groups = [];
        foreach (self::MENUS as $menu) {
            $groupKey = $menu['group_key'];
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'group_key' => $groupKey,
                    'group_title' => $menu['group_title'],
                    'menus' => [],
                ];
            }
            $actions = [];
            foreach ($menu['actions'] as $action) {
                $code = $menu['menu_key'] . ':' . $action['action'];
                if ($menu['menu_key'] === PermissionRegistry::SIDEBAR_ROLE && $action['action'] === 'permission:update') {
                    $code = PermissionRegistry::ROLE_PERMISSION_UPDATE;
                }
                $actions[] = [
                    'code' => $code,
                    'action' => $action['action'],
                    'label' => $action['label'],
                    'description' => null,
                ];
            }
            $groups[$groupKey]['menus'][] = [
                'menu_key' => $menu['menu_key'],
                'title' => $menu['title'],
                'description' => null,
                'actions' => $actions,
            ];
        }

        return ['items' => array_values($groups)];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{name: string, remark: ?string, status: int}
     */
    private function draft(array $body): array
    {
        $name = OrgInput::requiredText($body, 'name');
        if (mb_strlen($name) > 20) {
            throw OrgException::invalid(['name' => ['名称最多 20 个字']]);
        }
        $remark = OrgInput::optionalText($body, 'remark');
        if ($remark !== null && mb_strlen($remark) > 100) {
            throw OrgException::invalid(['remark' => ['说明最多 100 个字']]);
        }

        return ['name' => $name, 'remark' => $remark, 'status' => OrgInput::status($body, 1)];
    }

    /**
     * 复制角色不能绕过权限与数据范围边界；调用方已在事务内锁住源角色。
     *
     * @param array<string, mixed> $source
     */
    private function assertCopyWithinActor(int $id, array $source, OrgActor $actor): void
    {
        if ($actor->isSuper) {
            return;
        }
        if ($this->truthy($source['is_super'] ?? false)) {
            throw OrgException::denied();
        }
        $codes = $this->connection->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$id],
        );
        foreach ($codes as $code) {
            if (is_string($code) && $code !== '' && !$actor->can($code)) {
                throw OrgException::denied();
            }
        }
        $deptIds = [];
        foreach ($this->connection->fetchFirstColumn('SELECT dept_id FROM sand_system_role_dept WHERE role_id = ? ORDER BY dept_id', [$id]) as $deptId) {
            if (is_numeric($deptId)) {
                $deptIds[] = (int) $deptId;
            }
        }
        $this->scopes->assertWritable(OrgSql::str($source['data_scope'] ?? 'self'), $deptIds, $id, $actor);
    }

    /** 越权类拒绝写持久业务审计；失败不覆盖原拒绝，目标业务状态已由事务回滚保持零变化。 */
    private function recordDenied(
        OrgException $error,
        OrgActor $actor,
        string $action,
        string $targetType,
        string $targetId,
        string $targetLabel,
        string $requestId,
        ?string $ip,
        ?string $device,
    ): void {
        if (!in_array($error->errorCode, [
            \Sandadmin\Contract\Generated\ErrorCodeRegistry::PERMISSION_DENIED,
            \Sandadmin\Contract\Generated\ErrorCodeRegistry::SUDO_REQUIRED,
            \Sandadmin\Contract\Generated\ErrorCodeRegistry::SYSTEM_ROLE_READONLY,
            \Sandadmin\Contract\Generated\ErrorCodeRegistry::SELF_LOCKOUT,
        ], true)) {
            return;
        }
        try {
            $this->audit->record(
                $actor,
                'role',
                $action,
                ErrorText::detail('audit_role_denied'),
                $targetType,
                $targetId,
                $targetLabel,
                $requestId,
                $ip,
                $device,
                ['result' => 'denied', 'code' => $error->errorCode],
                false,
            );
        } catch (\Throwable $auditError) {
            error_log('角色越权拒绝审计失败 ' . $auditError::class . ': ' . $auditError->getMessage());
        }
    }

    /** 用户写路径先锁活跃超管和持有人，再锁角色；删除角色沿用同一顺序，避免两类写互相等待。 */
    private function lockActiveSuperUsers(): void
    {
        $this->connection->fetchAllAssociative(
            'SELECT id FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL ORDER BY id' . $this->forUpdateClause(),
        );
    }

    /**
     * 角色写和用户写统一先用户后角色。名单在持角色锁后变长时整笔回滚重试，
     * 重试会从最新的持有人名单重新按顺序加锁。
     *
     * @param \Closure(array<int, array<string, mixed>>): void $work
     */
    private function withHolderLockOrder(int $roleId, \Closure $work): void
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $this->connection->transactional(function () use ($roleId, $work): void {
                    $this->lockActiveSuperUsers();
                    $work->__invoke($this->lockHolderRows($roleId));
                });
                return;
            } catch (HolderSetChanged) {
                if ($attempt >= 3) {
                    throw OrgException::stale();
                }
            }
        }
    }

    /**
     * 角色行锁到手后重新确认没有新持有人；新持有人还没按顺序锁用户行，
     * 只能交给外层重试，不能在这里倒回去补锁。
     *
     * @param array<int, array<string, mixed>> $holderRows
     *
     * @return list<int>
     */
    private function assertCurrentHoldersLocked(int $roleId, array $holderRows): array
    {
        $userIds = $this->holderUserIds($roleId);
        foreach ($userIds as $userId) {
            if (!isset($holderRows[$userId])) {
                throw new HolderSetChanged();
            }
        }

        return $userIds;
    }

    /**
     * 先按编号锁住删除前的持有人。角色锁到手后如果名单变长，外层会回滚重试，
     * 不能在这种情况下持角色锁后回头补锁用户。
     *
     * @return array<int, array<string, mixed>>
     */
    private function lockHolderRows(int $roleId): array
    {
        $rows = [];
        foreach ($this->holderUserIds($roleId) as $userId) {
            try {
                $rows[$userId] = $this->userAuthorization->lockUser($userId);
            } catch (OrgException $error) {
                if ($error->errorCode === ErrorCodeRegistry::USER_NOT_FOUND) {
                    throw new HolderSetChanged();
                }
                throw $error;
            }
        }

        return $rows;
    }

    /** @return list<int> */
    private function holderUserIds(int $roleId): array
    {
        $holders = $this->connection->fetchFirstColumn(
            'SELECT ur.user_id FROM sand_system_user_role ur'
            . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
            . ' WHERE ur.role_id = ? ORDER BY ur.user_id',
            [$roleId],
        );
        $userIds = [];
        foreach ($holders as $userId) {
            $userIds[] = OrgSql::int($userId);
        }
        $userIds = array_values(array_unique($userIds));
        sort($userIds);

        return $userIds;
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    /**
     * 角色行是成员关系变化的串行点：用户写路径授权时已按编号锁同一批角色，
     * 这里先持锁再查持有人，避免用过期名单批准数据范围。
     *
     * @param list<int> $roleIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function lockRoleRows(array $roleIds): array
    {
        $roleIds = array_values(array_unique($roleIds));
        sort($roleIds);
        $rows = [];
        foreach ($roleIds as $roleId) {
            $row = $this->connection->fetchAssociative(
                'SELECT id, name, remark, is_system, is_super, status, data_scope, authz_version, update_time'
                . ' FROM sand_system_role WHERE id = :id' . $this->forUpdateClause(),
                ['id' => $roleId],
            );
            if (is_array($row)) {
                $rows[$roleId] = $row;
            }
        }

        return $rows;
    }

    private function forUpdateClause(): string
    {
        $platform = $this->connection->getDatabasePlatform();

        return $platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }

    /** @return array<string, mixed> */
    private function requireRow(int $id): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, name, remark, is_system, is_super, status, data_scope, authz_version, update_time,'
            . ' (SELECT COUNT(*) FROM sand_system_user_role ur JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL WHERE ur.role_id = sand_system_role.id) AS user_count'
            . ' FROM sand_system_role WHERE id = ?',
            [$id],
        );
        if ($row === false) {
            throw OrgException::roleNotFound();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireRoleGuardRow(int $id): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, name, is_system, is_super FROM sand_system_role WHERE id = ?',
            [$id],
        );
        if ($row === false) {
            throw OrgException::roleNotFound();
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function assertWritable(array $row): void
    {
        $isSystem = ($row['is_system'] ?? null) === true || ($row['is_system'] ?? null) === 't' || ($row['is_system'] ?? null) === 1 || ($row['is_system'] ?? null) === '1';
        $isSuper = ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 't' || ($row['is_super'] ?? null) === 1 || ($row['is_super'] ?? null) === '1';
        if ($isSystem || $isSuper) {
            throw OrgException::systemRole();
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function item(array $row): array
    {
        $isSystem = ($row['is_system'] ?? null) === true || ($row['is_system'] ?? null) === 't' || ($row['is_system'] ?? null) === 1 || ($row['is_system'] ?? null) === '1';
        $isSuper = ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 't' || ($row['is_super'] ?? null) === 1 || ($row['is_super'] ?? null) === '1';

        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'name' => OrgSql::str($row['name'] ?? null),
            'remark' => ($row['remark'] ?? null) === null ? null : OrgSql::str($row['remark']),
            'is_system' => $isSystem,
            'is_super' => $isSuper,
            'status' => OrgSql::statusName(OrgSql::int($row['status'] ?? 1)),
            'data_scope' => OrgSql::str($row['data_scope'] ?? 'dept_and_child'),
            'user_count' => OrgSql::int($row['user_count'] ?? 0),
            'update_time' => OrgSql::time($row['update_time'] ?? null) ?? '',
        ];
    }

    /** @param list<int> $deptIds */
    private function assertDeptIdsExist(array $deptIds): void
    {
        $unique = array_values(array_unique($deptIds));
        if ($unique === []) {
            return;
        }
        $found = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_dept WHERE id IN (' . implode(',', $unique) . ')',
        ));
        if ($found !== count($unique)) {
            throw OrgException::invalid(['dept_ids' => [ErrorText::detail('role_scope_dept_missing')]]);
        }
    }

    /** @return list<string> */
    private function assignedPermissionCodes(int $roleId): array
    {
        $codes = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        ) as $code) {
            if (is_string($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /** @return array<string, true> */
    private function knownPermissionCodes(): array
    {
        $known = [];
        foreach ($this->permissionTree()['items'] as $group) {
            $menus = $group['menus'] ?? [];
            if (!is_array($menus)) {
                continue;
            }
            foreach ($menus as $menu) {
                if (!is_array($menu)) {
                    continue;
                }
                $actions = $menu['actions'] ?? [];
                if (!is_array($actions)) {
                    continue;
                }
                foreach ($actions as $action) {
                    if (is_array($action) && is_string($action['code'] ?? null)) {
                        $known[$action['code']] = true;
                    }
                }
            }
        }

        return $known;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private function submittedCodeList(array $body): array
    {
        $invalid = OrgException::invalid(['permission_codes' => ['权限清单不正确']]);
        if (!isset($body['permission_codes']) || !is_array($body['permission_codes'])) {
            throw $invalid;
        }
        $codes = [];
        foreach ($body['permission_codes'] as $code) {
            if (!is_string($code)) {
                throw $invalid;
            }
            $codes[] = $code;
        }

        return array_values(array_unique($codes));
    }

    /**
     * 权限树外的存量码只许提交，不许新增。插件卸载、契约下线或兼容期内的
     * 旧授权由保存流程自动保留；当前宿主权限码以提交清单为准。
     *
     * @param list<string> $submittedCodes
     * @param list<string> $existingCodes
     * @param array<string, true> $knownCodes
     *
     * @return list<string>
     */
    private function codeList(array $submittedCodes, array $existingCodes, array $knownCodes): array
    {
        $existing = array_fill_keys($existingCodes, true);
        foreach ($submittedCodes as $code) {
            if (!isset($knownCodes[$code]) && !isset($existing[$code])) {
                throw OrgException::invalid(['permission_codes' => ['有不认识的权限']]);
            }
        }

        return $submittedCodes;
    }

    private function positiveQueryInt(mixed $raw, string $field, int $default, int $max): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        $value = null;
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', $raw) === 1) {
            $value = (int) $raw;
        }
        if ($value === null || $value < 1 || $value > $max) {
            $message = $field === 'page_size' ? '每页条数要在 1 到 100 之间' : ErrorText::detail('page_invalid');
            throw OrgException::invalid([$field => [$message]]);
        }

        return $value;
    }

    private function refreshHolderAdminFlags(int $roleId): void
    {
        $ids = [];
        foreach ($this->connection->iterateColumn(
            'SELECT user_id FROM sand_system_user_role WHERE role_id = ?',
            [$roleId],
        ) as $userId) {
            if (is_numeric($userId)) {
                $ids[] = (int) $userId;
            }
        }
        $this->refreshAdminFlags($ids);
    }

    /**
     * 角色权限或启停变化后重算持有人的管理员物化标记；否则 session 空闲分档
     * 要到下次人工编辑用户才会跟上真实权限。
     *
     * @param list<int> $userIds
     */
    private function refreshAdminFlags(array $userIds): void
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return;
        }
        $adminCodes = implode(', ', array_map(static fn (string $code): string => "'" . $code . "'", PermissionRegistry::ADMIN_CODES));
        $this->connection->executeStatement(
            'UPDATE sand_system_user SET is_admin = CASE WHEN EXISTS ('
            . 'SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' LEFT JOIN sand_system_role_permission rp ON rp.role_id = r.id'
            . ' WHERE ur.user_id = sand_system_user.id'
            . ' AND (r.is_super OR rp.permission_code IN (' . $adminCodes . '))'
            . ') THEN TRUE ELSE FALSE END, update_time = CURRENT_TIMESTAMP'
            . ' WHERE id IN (:ids)',
            ['ids' => $userIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }

    private function revokeHolderSessions(int $roleId): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_system_user SET authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP'
            . ' WHERE delete_time IS NULL AND id IN (SELECT user_id FROM sand_system_user_role WHERE role_id = :id)',
            ['id' => $roleId],
        );
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'kicked\''
            . ' WHERE revoked_time IS NULL AND user_id IN (SELECT user_id FROM sand_system_user_role WHERE role_id = :id)',
            ['id' => $roleId],
        );
    }

    /** @param list<string> $codes */
    private function guardSelfLockout(int $roleId, array $codes, OrgActor $actor): void
    {
        if ($actor->isSuper || $actor->userId <= 0) {
            return;
        }
        $holds = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user_role WHERE user_id = ? AND role_id = ?',
            [$actor->userId, $roleId],
        ));
        if ($holds !== 1) {
            return;
        }
        if (in_array(PermissionRegistry::ROLE_PERMISSION_UPDATE, $codes, true)) {
            return;
        }
        $elsewhere = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission rp'
            . ' JOIN sand_system_user_role ur ON ur.role_id = rp.role_id'
            . ' WHERE ur.user_id = ? AND ur.role_id <> ? AND rp.permission_code = \''
            . PermissionRegistry::ROLE_PERMISSION_UPDATE . '\'',
            [$actor->userId, $roleId],
        ));
        if ($elsewhere === 0 && $actor->can(PermissionRegistry::ROLE_PERMISSION_UPDATE)) {
            throw OrgException::selfLockout();
        }
    }
}
