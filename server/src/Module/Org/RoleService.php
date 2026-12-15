<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Auth\DataScopeConstraint;
use Sandadmin\Infra\Db\SqlDialect;

/** 角色、数据范围和权限码。系统角色拒绝改、停、删。 */
final class RoleService
{
    /** @var list<array{group_key: string, group_title: string, menu_key: string, title: string, actions: list<array{action: string, label: string}>}> */
    private const MENUS = PermissionRegistry::TREE;

    /** @var list<string> */
    private const SCOPES = ['all', 'dept_and_child', 'dept', 'self', 'custom'];

    private ?SqlDialect $dialect = null;
    private readonly AuthzVersionService $versions;
    private readonly DataScopeResolver $scopes;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrgAudit $audit,
        private readonly OrgIdempotency $keys,
        ?AuthzVersionService $versions = null,
        ?DataScopeResolver $scopes = null,
    ) {
        $this->versions = $versions ?? new AuthzVersionService($connection);
        $this->scopes = $scopes ?? new DataScopeResolver($connection);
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
        $page = is_numeric($query['page'] ?? null) ? max(1, (int) $query['page']) : 1;
        $pageSize = is_numeric($query['page_size'] ?? null) ? (int) $query['page_size'] : 20;
        if ($pageSize < 1 || $pageSize > 100) {
            throw OrgException::invalid(['page_size' => ['每页条数要在 1 到 100 之间']]);
        }
        $where = ['1=1'];
        $params = [];
        $keyword = is_string($query['keyword'] ?? null) ? trim($query['keyword']) : '';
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
                $this->lockAllRoles();
                $currentActor = $this->freshActor($actor, PermissionRegistry::ROLE_CREATE);
                $inserted = $this->dialect()->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_role (name, code, remark, status, created_by, updated_by)'
                    . ' VALUES (:name, :code, :remark, :status, :by, :by)',
                    [
                        'name' => $draft['name'],
                        'code' => 'role_' . bin2hex(random_bytes(8)),
                        'remark' => $draft['remark'],
                        'status' => $draft['status'],
                        'by' => $currentActor->writerId(),
                    ],
                    'sand_system_role',
                    ['id'],
                );
                $createdId = OrgSql::int($inserted['id'] ?? null);
                $this->audit->record($currentActor, 'role', 'create', '添加了角色' . $draft['name'], 'role', (string) $createdId, $draft['name'], $requestId, $ip, $device);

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
        $this->assertWritable($before);
        $draft = $this->draft($body);
        $draft['status'] = OrgInput::keptStatus($body, OrgSql::int($before['status'] ?? 1));
        try {
            $this->connection->transactional(function () use ($id, $draft, $actor, $before, $requestId, $ip, $device): void {
                $this->lockAllRoles();
                $currentActor = $this->freshActor($actor, PermissionRegistry::ROLE_UPDATE);
                $current = $this->requireRow($id);
                $this->assertWritable($current);
                $actorScope = $this->scopes->resolveForActor($currentActor);
                $this->assertRoleDefinitionCeiling($current, $currentActor, $actorScope);
                $this->connection->executeStatement(
                    'UPDATE sand_system_role SET name = :name, remark = :remark, status = :status, authz_version = authz_version + 1, updated_by = :by, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                    ['name' => $draft['name'], 'remark' => $draft['remark'], 'status' => $draft['status'], 'by' => $currentActor->writerId(), 'id' => $id],
                );
                $this->assertHolderScopeCeiling($id, $actorScope);
                $this->refreshMfaPolicy($id);
                $this->versions->bumpRoleHolders([$id], AuthzVersionService::CAUSE_ROLE_CHANGED);
                $this->audit->record(
                    $currentActor,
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
    public function remove(int $id, ?int $replacementRoleId, OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $row = $this->requireRow($id);
        $this->assertWritable($row);
        $name = OrgSql::str($row['name'] ?? null);
        $moved = 0;
        $replacementName = null;
        $this->connection->transactional(function () use ($id, $replacementRoleId, $actor, $name, $requestId, $ip, $device, &$moved, &$replacementName): void {
            $this->lockAllRoles();
            $currentActor = $this->freshActor($actor, PermissionRegistry::ROLE_DELETE);
            $current = $this->requireRow($id);
            $this->assertWritable($current);
            $actorScope = $this->scopes->resolveForActor($currentActor);
            $this->assertRoleDefinitionCeiling($current, $currentActor, $actorScope);
            $holders = $this->connection->fetchFirstColumn(
                'SELECT ur.user_id FROM sand_system_user_role ur'
                . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
                . ' WHERE ur.role_id = ?',
                [$id],
            );
            $userIds = [];
            foreach ($holders as $userId) {
                $userIds[] = OrgSql::int($userId);
            }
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
                $replacement = $this->requireRow($replacementRoleId);
                $this->assertRoleDefinitionCeiling($replacement, $currentActor, $actorScope);
                $replacementName = OrgSql::str($replacement['name'] ?? null);
                $this->connection->executeStatement(
                    'INSERT INTO sand_system_user_role (user_id, role_id)'
                    . ' SELECT ur.user_id, :new_id FROM sand_system_user_role ur'
                    . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
                    . ' WHERE ur.role_id = :old_id'
                    . ' AND NOT EXISTS (SELECT 1 FROM sand_system_user_role held WHERE held.user_id = ur.user_id AND held.role_id = :new_id)',
                    ['new_id' => $replacementRoleId, 'old_id' => $id],
                );
                $this->assertHolderScopeCeiling($replacementRoleId, $actorScope);
            }
            $this->versions->bumpUsers($userIds, AuthzVersionService::CAUSE_ROLE_CHANGED);
            $this->connection->executeStatement('DELETE FROM sand_system_role WHERE id = ?', [$id]);
            $detail = $replacementName === null ? '删除了角色' . $name : '删除了角色' . $name . '，' . $moved . '个人换成了' . $replacementName;
            $this->audit->record($currentActor, 'role', 'delete', $detail, 'role', (string) $id, $name, $requestId, $ip, $device);
        });

        return ['moved_count' => $moved, 'replacement_role_name' => $replacementName];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function copy(int $id, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?string $idempotencyKey = null): array
    {
        $this->requireRow($id);
        $name = OrgInput::requiredText($body, 'name');
        if (mb_strlen($name) > 20) {
            throw OrgException::invalid(['name' => ['名称最多 20 个字']]);
        }
        try {
            return $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'role.copy.' . $id, $body, function () use ($id, $name, $actor, $requestId, $ip, $device): array {
                $this->lockAllRoles();
                $currentActor = $this->freshActor($actor, PermissionRegistry::ROLE_CREATE);
                $currentSource = $this->requireRow($id);
                $sourceScope = OrgSql::str($currentSource['data_scope'] ?? 'self');
                $this->assertRoleDefinitionCeiling($currentSource, $currentActor, $this->scopes->resolveForActor($currentActor));
                $copiedRow = $this->dialect()->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_role (name, code, remark, data_scope, status, created_by, updated_by)'
                    . ' VALUES (:name, :code, :remark, :scope, 1, :by, :by)',
                    [
                        'name' => $name,
                        'code' => 'role_' . bin2hex(random_bytes(8)),
                        'remark' => $currentSource['remark'] ?? null,
                        'scope' => $sourceScope,
                        'by' => $currentActor->writerId(),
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
                $this->audit->record($currentActor, 'role', 'create', '复制了角色' . $name, 'role', (string) $created, $name, $requestId, $ip, $device);

                return $this->show($created);
            });
        } catch (\Throwable $error) {
            OrgDbMap::map($error);
        }
    }

    public function setStatus(int $id, int $status, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        $row = $this->requireRow($id);
        $this->assertWritable($row);
        $name = OrgSql::str($row['name'] ?? null);
        $this->connection->transactional(function () use ($id, $status, $actor, $name, $requestId, $ip, $device): void {
            $this->lockAllRoles();
            $currentActor = $this->freshActor($actor, PermissionRegistry::ROLE_UPDATE);
            $current = $this->requireRow($id);
            $this->assertWritable($current);
            $actorScope = $this->scopes->resolveForActor($currentActor);
            $this->assertRoleDefinitionCeiling($current, $currentActor, $actorScope);
            $this->connection->executeStatement(
                'UPDATE sand_system_role SET status = :status, authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                ['status' => $status, 'id' => $id],
            );
            $this->assertHolderScopeCeiling($id, $actorScope);
            $this->refreshMfaPolicy($id);
            $this->versions->bumpRoleHolders([$id], AuthzVersionService::CAUSE_ROLE_CHANGED);
            $verb = $status === 2 ? '停用了角色' : '启用了角色';
            $this->audit->record($currentActor, 'role', 'update', $verb . $name, 'role', (string) $id, $name, $requestId, $ip, $device);
        });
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
        $row = $this->requireRow($id);
        $this->assertWritable($row);
        $scope = OrgInput::requiredText($body, 'data_scope');
        if (!in_array($scope, self::SCOPES, true)) {
            throw OrgException::scopeInvalid();
        }
        $deptIds = OrgInput::idList($body, 'dept_ids', false);
        if (($scope === 'custom' || $scope === 'dept') && $deptIds === [] && $scope === 'custom') {
            throw OrgException::deptRequired();
        }
        $codes = $this->codeList($body);
        $version = OrgInput::optionalId($body, 'base_version') ?? 0;
        if (!array_key_exists('base_version', $body)) {
            throw OrgException::invalid(['base_version' => ['缺少版本号']]);
        }
        $rawVersion = $body['base_version'];
        $baseVersion = is_numeric($rawVersion) ? (int) $rawVersion : -1;
        if ($baseVersion !== OrgSql::int($row['authz_version'] ?? 0)) {
            throw OrgException::stale();
        }
        unset($version);
        $name = OrgSql::str($row['name'] ?? null);
        $affected = 0;
        $this->connection->transactional(function () use ($id, $baseVersion, $scope, $deptIds, $codes, $actor, $name, $requestId, $ip, $device, &$affected): void {
            $this->lockAllRoles();
            $currentActor = $this->freshActor($actor, PermissionRegistry::ROLE_PERMISSION_UPDATE);
            $current = $this->requireRow($id);
            $this->assertWritable($current);
            if ($baseVersion !== OrgSql::int($current['authz_version'] ?? 0)) {
                throw OrgException::stale();
            }
            $this->guardSelfLockout($id, $codes, $currentActor);
            $this->assertGrantablePermissions($codes, $currentActor);
            $actorScope = $this->scopes->resolveForActor($currentActor);
            $this->assertGrantableScope($scope, $deptIds, $actorScope);
            $this->connection->executeStatement('DELETE FROM sand_system_role_permission WHERE role_id = ?', [$id]);
            foreach ($codes as $code) {
                $this->connection->insert('sand_system_role_permission', ['role_id' => $id, 'permission_code' => $code]);
            }
            $this->connection->executeStatement('DELETE FROM sand_system_role_dept WHERE role_id = ?', [$id]);
            foreach ($deptIds as $deptId) {
                $this->connection->insert('sand_system_role_dept', ['role_id' => $id, 'dept_id' => $deptId]);
            }
            $this->connection->executeStatement(
                'UPDATE sand_system_role SET data_scope = :scope, authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                ['scope' => $scope, 'id' => $id],
            );
            $this->assertHolderScopeCeiling($id, $actorScope);
            $this->refreshMfaPolicy($id);
            $affected = $this->versions->bumpRoleHolders([$id], AuthzVersionService::CAUSE_DATA_SCOPE_CHANGED);
            $this->audit->record($currentActor, 'role', 'update', '保存了角色' . $name . '的权限', 'role', (string) $id, $name, $requestId, $ip, $device);
        });

        return ['affected_users' => $affected];
    }

    /** 角色权限或启停变化后，立即按实时角色权限重算强制 MFA 并限制未绑定管理员旧会话。 */
    private function refreshMfaPolicy(int $roleId): void
    {
        $holders = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT ur.user_id FROM sand_system_user_role ur'
            . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
            . ' WHERE ur.role_id = :role_id',
            ['role_id' => $roleId],
        );
        foreach ($holders as $rawUserId) {
            $userId = OrgSql::int($rawUserId);
            if ($userId <= 0) {
                continue;
            }
            $row = $this->connection->fetchAssociative(
                'SELECT u.is_super,'
                . ' EXISTS ('
                . ' SELECT 1 FROM sand_system_user_role aur'
                . ' JOIN sand_system_role ar ON ar.id = aur.role_id AND ar.status = 1'
                . ' JOIN sand_system_role_permission arp ON arp.role_id = ar.id'
                . ' WHERE aur.user_id = u.id AND arp.permission_code IN (:admin_codes)'
                . ' ) AS effective_admin,'
                . ' EXISTS ('
                . ' SELECT 1 FROM sand_system_user_role mr'
                . ' JOIN sand_system_role rr ON rr.id = mr.role_id AND rr.status = 1 AND rr.must_enroll_mfa'
                . ' WHERE mr.user_id = u.id'
                . ' ) AS role_requires_mfa,'
                . ' EXISTS ('
                . ' SELECT 1 FROM sand_system_mfa_credential mc'
                . ' WHERE mc.user_id = u.id AND mc.confirmed_time IS NOT NULL'
                . ' ) AS has_mfa'
                . ' FROM sand_system_user u WHERE u.id = :user_id',
                ['user_id' => $userId, 'admin_codes' => PermissionRegistry::ADMIN_CODES],
                ['admin_codes' => ArrayParameterType::STRING],
            );
            if (!is_array($row)) {
                continue;
            }
            $effectiveAdmin = $this->truthy($row['is_super'] ?? null) || $this->truthy($row['effective_admin'] ?? null);
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET is_admin = :is_admin, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                ['is_admin' => (int) $this->dialect()->booleanValue($effectiveAdmin), 'id' => $userId],
            );
            if (($effectiveAdmin || $this->truthy($row['role_requires_mfa'] ?? null)) && !$this->truthy($row['has_mfa'] ?? null)) {
                $this->connection->executeStatement(
                    "UPDATE sand_system_session SET access_scope = 'mfa_enroll'"
                    . ' WHERE user_id = :user_id AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                    ['user_id' => $userId],
                );
            }
        }
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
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

    /** 角色授权读操作人权限时锁住全部角色行，与用户授权共用同一串行点。 */
    private function lockAllRoles(): void
    {
        $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_role ORDER BY id' . $this->forUpdate(),
        );
    }

    /** 写事务内锁操作人用户行，权限版本递增会争抢同一行从而形成串行点。 */
    private function lockUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_user WHERE id = ?' . $this->forUpdate(),
            [$userId],
        );
    }

    /** 重新读取操作人本人、角色与权限码；调用前必须先锁角色与本人用户行。 */
    private function freshActor(OrgActor $actor, string $permission): OrgActor
    {
        $this->lockUser($actor->userId);
        $row = $this->connection->fetchAssociative(
            'SELECT id, nickname, dept_id, is_super, status FROM sand_system_user WHERE id = ? AND delete_time IS NULL',
            [$actor->userId],
        );
        if (!is_array($row) || OrgSql::int($row['status'] ?? 2) !== 1) {
            throw OrgException::unauthenticated();
        }
        $isSuper = ($row['is_super'] ?? false) === true || OrgSql::int($row['is_super'] ?? null) === 1;
        $hasSudo = false;
        if ($actor->sessionId !== null) {
            $session = $this->connection->fetchAssociative(
                'SELECT sudo_scope, (sudo_until_time IS NOT NULL AND sudo_until_time > CURRENT_TIMESTAMP) AS has_sudo_window'
                . ' FROM sand_system_session'
                . ' WHERE id = :id AND user_id = :user_id AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                ['id' => $actor->sessionId, 'user_id' => $actor->userId],
            );
            if (!is_array($session)) {
                throw OrgException::unauthenticated();
            }
            $sudoWindow = ($session['has_sudo_window'] ?? false) === true || OrgSql::int($session['has_sudo_window'] ?? null) === 1;
            $hasSudo = $sudoWindow && ($session['sudo_scope'] ?? null) === 'general';
        }

        $current = new OrgActor(
            $actor->userId,
            OrgSql::str($row['nickname'] ?? null),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            $isSuper,
            $isSuper ? ['*'] : $this->permissionCodesForUser($actor->userId),
            $hasSudo,
            $actor->sessionId,
        );
        if (!$current->can($permission)) {
            throw OrgException::denied();
        }

        return $current;
    }

    /** @return list<string> */
    private function permissionCodesForUser(int $userId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT rp.permission_code FROM sand_system_role_permission rp'
            . ' JOIN sand_system_role r ON r.id = rp.role_id AND r.status = 1'
            . ' JOIN sand_system_user_role ur ON ur.role_id = rp.role_id WHERE ur.user_id = ?',
            [$userId],
        );
        $codes = [];
        foreach ($rows as $code) {
            if (is_string($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private function forUpdate(): string
    {
        return stripos($this->connection->getDriver()::class, 'sqlite') === false ? ' FOR UPDATE' : '';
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

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private function codeList(array $body): array
    {
        if (!isset($body['permission_codes']) || !is_array($body['permission_codes'])) {
            throw OrgException::invalid(['permission_codes' => ['权限清单不正确']]);
        }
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
        $codes = [];
        foreach ($body['permission_codes'] as $code) {
            if (!is_string($code) || !isset($known[$code])) {
                throw OrgException::invalid(['permission_codes' => ['有不认识的权限']]);
            }
            $codes[] = $code;
        }

        return array_values(array_unique($codes));
    }

    /** @return list<string> */
    private function permissionCodesForRole(int $roleId): array
    {
        $codes = [];
        foreach ($this->connection->iterateColumn(
            'SELECT permission_code FROM sand_system_role_permission WHERE role_id = ? ORDER BY permission_code',
            [$roleId],
        ) as $code) {
            if (is_string($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /** @return list<int> */
    private function deptIdsForRole(int $roleId): array
    {
        $deptIds = [];
        foreach ($this->connection->iterateColumn(
            'SELECT dept_id FROM sand_system_role_dept WHERE role_id = ? ORDER BY dept_id',
            [$roleId],
        ) as $deptId) {
            if (is_numeric($deptId) && (int) $deptId > 0) {
                $deptIds[] = (int) $deptId;
            }
        }

        return $deptIds;
    }

    /** @param list<string> $codes 角色授出的权限集不得超过操作人当前权限集。 */
    private function assertGrantablePermissions(array $codes, OrgActor $actor): void
    {
        if ($actor->isSuper) {
            return;
        }
        $held = array_fill_keys($actor->permissions, true);
        foreach ($codes as $code) {
            if (!isset($held[$code])) {
                throw OrgException::denied();
            }
        }
    }

    /** @param list<int> $deptIds 角色授出的数据范围不得宽于操作人当前有效范围。 */
    private function assertGrantableScope(string $scope, array $deptIds, DataScopeConstraint $actorScope): void
    {
        if ($actorScope->unrestricted) {
            return;
        }
        if ($actorScope->isDenied() || $scope === 'all') {
            throw OrgException::denied();
        }
        if ($scope === 'self') {
            return;
        }
        if ($scope === 'dept') {
            if ($actorScope->ownDeptId === null) {
                throw OrgException::denied();
            }

            return;
        }
        if ($scope === 'dept_and_child') {
            if ($actorScope->deptTreeIds === []) {
                throw OrgException::denied();
            }

            return;
        }
        foreach ($deptIds as $deptId) {
            if (!$actorScope->allowsDept($deptId)) {
                throw OrgException::denied();
            }
        }
    }

    /**
     * 角色本身已含的权限码、超管归属与数据范围必须先落在操作人授权上限内。
     * 对禁用的动态范围角色，持有者结果在启用后的写入路径再复核。
     *
     * @param array<string, mixed> $row
     */
    private function assertRoleDefinitionCeiling(array $row, OrgActor $actor, DataScopeConstraint $actorScope): void
    {
        $roleId = OrgSql::int($row['id'] ?? null);
        if (!$actor->isSuper && $this->truthy($row['is_super'] ?? null)) {
            throw OrgException::denied();
        }
        $this->assertGrantablePermissions($this->permissionCodesForRole($roleId), $actor);
        $this->assertGrantableScope(
            OrgSql::str($row['data_scope'] ?? 'self'),
            $this->deptIdsForRole($roleId),
            $actorScope,
        );
    }

    /** 角色已有持有者在授权后的有效数据范围也必须被操作人授权前范围覆盖。 */
    private function assertHolderScopeCeiling(int $roleId, DataScopeConstraint $actorScope): void
    {
        if ($actorScope->unrestricted) {
            return;
        }
        foreach ($this->connection->iterateAssociative(
            'SELECT u.id, u.nickname, u.dept_id, u.is_super FROM sand_system_user_role ur'
            . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
            . ' WHERE ur.role_id = ? ORDER BY u.id',
            [$roleId],
        ) as $row) {
            $userId = OrgSql::int($row['id'] ?? null);
            if ($userId <= 0) {
                continue;
            }
            $targetDeptId = ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']);
            $targetActor = new OrgActor(
                $userId,
                OrgSql::str($row['nickname'] ?? null),
                $targetDeptId,
                $this->truthy($row['is_super'] ?? null),
                [],
            );
            $targetScope = $this->scopes->resolveForActor($targetActor);
            if ($targetScope->unrestricted) {
                throw OrgException::denied();
            }
            if ($targetScope->selfUserId !== null && !$actorScope->allowsUser($userId, $targetDeptId)) {
                throw OrgException::denied();
            }
            $deptIds = $targetScope->deptTreeIds;
            foreach ($targetScope->customDeptIds as $deptId) {
                if (!in_array($deptId, $deptIds, true)) {
                    $deptIds[] = $deptId;
                }
            }
            if ($targetScope->ownDeptId !== null && !in_array($targetScope->ownDeptId, $deptIds, true)) {
                $deptIds[] = $targetScope->ownDeptId;
            }
            foreach ($deptIds as $deptId) {
                if (!$actorScope->allowsDept($deptId)) {
                    throw OrgException::denied();
                }
            }
        }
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
