<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Auth\WeakPasswordRuntime;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\CsvCellCodec;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Module\Auth\SudoService;

/**
 * 用户管理写读。口令只以哈希落库，响应里不出现口令。
 * 停用前检查目前没有插件回调，清单为空。
 */
final class UserService
{
    /** @var list<string> 管理员高危码清单由契约 x-admin-permissions 派生 */
    private const ADMIN_CODES = PermissionRegistry::ADMIN_CODES;

    private ?SqlDialect $dialect = null;

    private readonly OrgScope $scopes;

    private readonly OrgUserAuthorization $authorization;

    private readonly SudoService $sudo;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrgAudit $audit,
        private readonly OrgIdempotency $keys,
        ?OrgScope $scopes = null,
        ?OrgUserAuthorization $authorization = null,
        ?SudoService $sudo = null,
    ) {
        $this->scopes = $scopes ?? new OrgScope($connection);
        $this->authorization = $authorization ?? new OrgUserAuthorization($connection, $this->scopes);
        $this->sudo = $sudo ?? new SudoService($connection, $audit);
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }

    /** 操作者数据范围与目标部门归属是授权依据：主从路由下先钉主库，副本滞后不许沿用旧归属放行。 */
    private function pinPrimaryForScope(?OrgActor $actor): void
    {
        if ($actor !== null && !$actor->isSuper && $this->connection instanceof PrimaryReadReplicaConnection) {
            $this->connection->ensureConnectedToPrimary();
        }
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function search(array $query, ?OrgActor $actor = null): array
    {
        $page = $this->page($query['page'] ?? null);
        $pageSize = $this->pageSize($query['page_size'] ?? null);
        $rawKeyword = $query['keyword'] ?? null;
        if ($rawKeyword !== null && !is_string($rawKeyword)) {
            throw OrgException::invalid(['keyword' => [ErrorText::detail('query_keyword_invalid')]]);
        }
        $keyword = is_string($rawKeyword) ? trim($rawKeyword) : '';
        if (mb_strlen($keyword) > 64) {
            throw OrgException::invalid(['keyword' => [ErrorText::detail('query_keyword_max_64')]]);
        }
        $status = $this->queryStatus($query['status'] ?? null);
        $deptId = $this->queryId($query['dept_id'] ?? null, 'dept_id');
        $roleId = $this->queryId($query['role_id'] ?? null, 'role_id');
        $postId = $this->queryId($query['post_id'] ?? null, 'post_id');
        $this->pinPrimaryForScope($actor);
        $deptIds = $deptId === null ? [] : $this->scopes->deptAndChildren($deptId);

        $where = ['u.delete_time IS NULL'];
        $params = [];
        if ($actor !== null) {
            [$scopeWhere, $scopeParams] = $this->visibleUserClause($actor);
            if ($scopeWhere !== null) {
                $where[] = $scopeWhere;
                $params += $scopeParams;
            }
        }
        if ($keyword !== '') {
            $dialect = $this->dialect();
            // username 为 NULL 时 like 结果等同空串不匹配：模式含转义后的字面字符，空串命中不了
            $where[] = '(' . $dialect->likeInsensitive('u.nickname', ':kw')
                . ' OR ' . $dialect->likeInsensitive('u.phone', ':kw')
                . ' OR ' . $dialect->likeInsensitive('u.username', ':kw') . ')';
            $params['kw'] = '%' . $dialect->escapeLike($keyword) . '%';
        }
        if ($status !== null) {
            $where[] = 'u.status = :status';
            $params['status'] = $status;
        }
        if ($deptIds !== []) {
            $where[] = 'u.dept_id IN (' . implode(',', $deptIds) . ')';
        }
        if ($roleId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM sand_system_user_role ur WHERE ur.user_id = u.id AND ur.role_id = :role_id)';
            $params['role_id'] = $roleId;
        }
        if ($postId !== null) {
            $where[] = 'u.post_id = :post_id';
            $params['post_id'] = $postId;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user u WHERE ' . $sqlWhere,
            $params,
        ));
        $params['lim'] = $pageSize;
        $params['off'] = ($page - 1) * $pageSize;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.username, u.nickname, u.phone, u.email, u.avatar_file_id, u.dept_id,'
            . ' d.name AS dept_name, u.post_id, p.name AS post_name, u.status, u.is_admin, u.is_super,'
            . ' u.must_change_password, u.last_login_time, u.create_time'
            . ' FROM sand_system_user u'
            . ' JOIN sand_system_dept d ON d.id = u.dept_id'
            . ' LEFT JOIN sand_system_post p ON p.id = u.post_id'
            . ' WHERE ' . $sqlWhere
            . ' ORDER BY u.create_time DESC, u.id DESC LIMIT :lim OFFSET :off',
            $params,
            ['lim' => ParameterType::INTEGER, 'off' => ParameterType::INTEGER],
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = OrgSql::int($row['id'] ?? null);
        }
        $roles = $this->rolesForUsers($ids);
        $items = [];
        foreach ($rows as $row) {
            $id = OrgSql::int($row['id'] ?? null);
            $pair = $roles[$id] ?? ['ids' => [], 'names' => []];
            $items[] = $this->listItem($row, $pair['ids'], $pair['names']);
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
        $draft = $this->draft($body, true);
        try {
            return $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'user.create', $body, function () use ($draft, $body, $actor, $requestId, $ip, $device): array {
                $this->lockActiveSuperUsers();
                $this->assertRefs($draft['dept_id'], $draft['post_id'], $draft['role_ids'], null, null, []);
                $this->authorization->assertCreateWithinActor($draft['role_ids'], $draft['dept_id'], $actor);
                $flags = $this->flagsForRoles($draft['role_ids']);
                if ($flags['is_admin']) {
                    $this->sudo->assertActive($actor);
                    (new OrgAuthority($this->connection))->assertConfirmed(true, $body['confirm'] ?? null);
                }
                $createdId = $this->insertUser($draft, $flags['is_super'], $flags['is_admin'], $actor->userId);
                $this->replaceRoles($createdId, $draft['role_ids']);
                $this->audit->record(
                    $actor,
                    'user',
                    'create',
                    '添加了用户' . $draft['nickname'],
                    'user',
                    (string) $createdId,
                    $draft['nickname'],
                    $requestId,
                    $ip,
                    $device,
                );

                return $this->show($createdId, $actor);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'create', 'user', 'new', $draft['nickname'], $requestId, $ip, $device);
            }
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
        $draft = $this->draft($body, false);
        try {
            $this->connection->transactional(function () use ($id, $draft, $body, $actor, $requestId, $ip, $device): void {
                $this->lockActiveSuperUsers();
                $before = $this->authorization->lockUser($id);
                $draft['status'] = OrgInput::keptStatus($body, OrgSql::int($before['status'] ?? 1));
                $beforeRoleIds = $this->authorization->roleIdsForUser($id);
                $this->assertRefs(
                    $draft['dept_id'],
                    $draft['post_id'],
                    $draft['role_ids'],
                    ($before['dept_id'] ?? null) === null ? null : OrgSql::int($before['dept_id']),
                    ($before['post_id'] ?? null) === null ? null : OrgSql::int($before['post_id']),
                    $beforeRoleIds,
                );
                $nextRoleIds = array_values(array_unique($draft['role_ids']));
                sort($beforeRoleIds);
                sort($nextRoleIds);
                $rolesChanged = $beforeRoleIds !== $nextRoleIds;
                $this->authorization->assertWriteWithinActor($before, $actor, $draft['role_ids'], $draft['dept_id']);
                $flags = $this->flagsForRoles($draft['role_ids']);
                $this->guardLastAdminLocked($before, $id, $draft['status'] === 1 && $flags['is_super']);
                if ($actor->userId === $id && $draft['status'] === 2) {
                    throw OrgException::invalid([], '不能停用你自己');
                }
                if ($actor->userId === $id && $this->truthy($before['is_super'] ?? false) && !$flags['is_super']) {
                    throw OrgException::invalid([], ErrorText::detail('user_self_super_demote_forbidden'));
                }
                $this->assertSuperTargetWritable($before, $actor, 'update');
                if ($rolesChanged || $this->truthy($before['is_super'] ?? false) || $flags['is_super']) {
                    $this->sudo->assertActive($actor);
                }
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET username = :username, phone = :phone, nickname = :nickname,'
                    . ' email = :email, dept_id = :dept_id, post_id = :post_id, status = :status,'
                    . ' is_super = :is_super, is_admin = :is_admin, updated_by = :by, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = :id AND delete_time IS NULL',
                    [
                        'username' => $draft['username'],
                        'phone' => $draft['phone'],
                        'nickname' => $draft['nickname'],
                        'email' => $draft['email'],
                        'dept_id' => $draft['dept_id'],
                        'post_id' => $draft['post_id'],
                        'status' => $draft['status'],
                        'is_super' => ($flags['is_super'] ? 1 : 0),
                        'is_admin' => ($flags['is_admin'] ? 1 : 0),
                        'by' => $actor->writerId(),
                        'id' => $id,
                    ],
                );
                $this->replaceRoles($id, $draft['role_ids']);
                if ($rolesChanged) {
                    $this->connection->executeStatement(
                        'UPDATE sand_system_user SET authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                        ['id' => $id],
                    );
                }
                if ($draft['status'] === 2) {
                    $this->revokeSessions($id, 'user_disabled');
                } elseif ($rolesChanged) {
                    $this->revokeSessions($id, 'kicked');
                }
                $this->audit->record(
                    $actor,
                    'user',
                    'update',
                    '保存了用户' . $draft['nickname'],
                    'user',
                    (string) $id,
                    $draft['nickname'],
                    $requestId,
                    $ip,
                    $device,
                    ['nickname' => ['before' => OrgSql::str($before['nickname'] ?? null), 'after' => $draft['nickname']]],
                );
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'update', 'user', (string) $id, is_string($body['nickname'] ?? null) ? $body['nickname'] : ErrorText::detail('audit_user_fallback_label'), $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }

        return $this->show($id, $actor);
    }

    /** @return array<string, mixed> */
    public function profile(int $id): array
    {
        $row = $this->requireAlive($id);
        $roles = $this->rolesForUsers([$id]);
        $pair = $roles[$id] ?? ['ids' => [], 'names' => []];

        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'username' => ($row['username'] ?? null) === null ? null : OrgSql::str($row['username']),
            'nickname' => OrgSql::str($row['nickname'] ?? null),
            'avatar' => null,
            'avatar_file_id' => ($row['avatar_file_id'] ?? null) === null ? null : (string) OrgSql::int($row['avatar_file_id']),
            'phone' => OrgSql::str($row['phone'] ?? null),
            'email' => ($row['email'] ?? null) === null ? null : OrgSql::str($row['email']),
            'dept_name' => ($row['dept_name'] ?? null) === null ? null : OrgSql::str($row['dept_name']),
            'post_name' => ($row['post_name'] ?? null) === null ? null : OrgSql::str($row['post_name']),
            'role_names' => $pair['names'],
            'password_changed_time' => OrgSql::time($row['password_changed_time'] ?? null) ?? '',
        ];
    }

    /** @return array<string, mixed> */
    public function passwordPolicy(int $id): array
    {
        $this->requireAlive($id);
        $admin = $this->holdsAdminTier($id);

        return [
            'tier' => $admin ? 'admin' : 'normal',
            'min_length' => $admin ? 10 : 8,
            'require_letter' => true,
            'require_digit' => true,
            'forbid_weak' => self::forbidWeak(),
            'forbid_same_as_username' => true,
            'forbid_same_as_previous' => 0,
        ];
    }

    /**
     * 校验旧口令后换新哈希。明文只用于校验，不写日志。
     * 改密成功时同一事务内吊销本人全部会话（含当前），再补发一枚新令牌；
     * 新令牌只在返回值里出现一次，库里存 SHA-256 哈希。
     *
     * @return array{changed: true, token: string}
     */
    public function changePassword(int $id, string $oldPassword, string $newPassword, ?string $ip = null, ?string $device = null): array
    {
        $row = $this->requireAlive($id);
        $stored = $this->connection->fetchOne(
            'SELECT password_hash FROM sand_system_user WHERE id = :id AND delete_time IS NULL',
            ['id' => $id],
        );
        $hash = is_string($stored) ? $stored : '';
        if ($hash === '' || !password_verify($oldPassword, $hash)) {
            throw self::invalidOldPassword();
        }
        $policy = $this->passwordPolicy($id);
        $minLength = is_int($policy['min_length']) ? $policy['min_length'] : 8;
        if (strlen($newPassword) < $minLength) {
            throw OrgException::invalid(
                ['new_password' => ["密码太短了，至少要 {$minLength} 位"]],
                '密码太短了',
            );
        }
        if (preg_match('/[A-Za-z]/', $newPassword) !== 1 || preg_match('/\d/', $newPassword) !== 1) {
            throw OrgException::invalid(
                ['new_password' => ['密码里要有字母和数字']],
                '密码里要有字母和数字',
            );
        }
        $username = is_string($row['username'] ?? null) ? $row['username'] : '';
        if ($username !== '' && strcasecmp($newPassword, $username) === 0) {
            throw OrgException::invalid(
                ['new_password' => ['密码不能和账号一样，请换一个']],
                '密码不能和账号一样，请换一个',
            );
        }
        self::assertNotWeak($newPassword, 'new_password');
        $token = bin2hex(random_bytes(32));
        $newHash = $this->hashPassword($newPassword);
        $this->connection->transactional(function () use ($id, $hash, $newHash, $token, $ip, $device): void {
            $locked = $this->connection->fetchAssociative(
                'SELECT password_hash FROM sand_system_user WHERE id = :id AND delete_time IS NULL FOR UPDATE',
                ['id' => $id],
            );
            $lockedHash = is_array($locked) && is_string($locked['password_hash'] ?? null) ? $locked['password_hash'] : '';
            if ($lockedHash === '' || !hash_equals($lockedHash, $hash)) {
                throw self::invalidOldPassword();
            }
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET password_hash = :hash, password_changed_time = CURRENT_TIMESTAMP,'
                . ' must_change_password = false, must_change_reason = NULL WHERE id = :id',
                ['hash' => $newHash, 'id' => $id],
            );
            $this->revokeSessions($id, 'password_changed');
            $this->issueSession($id, $token, $ip, $device);
        });

        return ['changed' => true, 'token' => $token];
    }

    private function holdsAdminTier(int $id): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = :id AND r.is_super = true',
            ['id' => $id],
        );

        return $found !== false && $found !== null;
    }

    /**
     * 只改本人能改的资料。部门、岗位、角色和启停状态保持原样。
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function updateProfile(int $id, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $before = $this->requireAlive($id);
        $nickname = OrgInput::requiredText($body, 'nickname');
        if (mb_strlen($nickname) > 20) {
            throw OrgException::invalid(['nickname' => ['姓名最多 20 个字']]);
        }
        $phone = OrgInput::requiredText($body, 'phone');
        if (preg_match('/^1[0-9]{10}$/', $phone) !== 1) {
            throw OrgException::invalid(['phone' => ['手机号要 11 位数字，请检查后再填']]);
        }
        $email = OrgInput::optionalText($body, 'email');
        if ($email !== null && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email) !== 1) {
            throw OrgException::invalid(['email' => ['邮箱格式不对，例如 name@company.com']]);
        }
        $avatarId = array_key_exists('avatar_file_id', $body)
            ? OrgInput::optionalId($body, 'avatar_file_id')
            : (($before['avatar_file_id'] ?? null) === null ? null : OrgSql::int($before['avatar_file_id']));
        if ($avatarId !== null) {
            $found = OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_file WHERE id = ?', [$avatarId]));
            if ($found !== 1) {
                throw OrgException::invalid(['avatar_file_id' => ['头像文件不存在']]);
            }
        }
        try {
            $this->connection->transactional(function () use ($id, $nickname, $phone, $email, $avatarId, $actor, $requestId, $ip, $device): void {
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET nickname = :nickname, phone = :phone, email = :email,'
                    . ' avatar_file_id = :avatar, updated_by = :by, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = :id AND delete_time IS NULL',
                    [
                        'nickname' => $nickname,
                        'phone' => $phone,
                        'email' => $email,
                        'avatar' => $avatarId,
                        'by' => $actor->writerId(),
                        'id' => $id,
                    ],
                );
                $this->audit->record($actor, 'user', 'update', '保存了个人资料' . $nickname, 'user', (string) $id, $nickname, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            OrgDbMap::map($error);
        }

        return $this->profile($id);
    }

    /** @return array<string, mixed> */
    public function show(int $id, ?OrgActor $actor = null): array
    {
        $this->pinPrimaryForScope($actor);
        $row = $this->requireAlive($id);
        if ($actor !== null) {
            $this->assertUserInScope($row, $actor);
        }
        $roles = $this->rolesForUsers([$id]);
        $pair = $roles[$id] ?? ['ids' => [], 'names' => []];
        $item = $this->listItem($row, $pair['ids'], $pair['names']);
        $roleRows = [];
        foreach ($pair['ids'] as $index => $roleId) {
            $roleRows[] = ['id' => (string) $roleId, 'name' => $pair['names'][$index] ?? ''];
        }
        $post = null;
        if ($row['post_id'] !== null) {
            $post = ['id' => (string) OrgSql::int($row['post_id']), 'name' => OrgSql::str($row['post_name'] ?? null)];
        }
        $item['dept_path'] = $this->deptPath(OrgSql::int($row['dept_id'] ?? null));
        $item['post'] = $post;
        $item['roles'] = $roleRows;
        $item['permissions'] = OrgSql::int($row['is_super'] ?? 0) === 1 || ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 't'
            ? ['*']
            : $this->permissionCodes($id);

        return $item;
    }

    public function remove(int $id, OrgActor $actor, string $requestId, ?string $ip, ?string $device, bool $confirmed = false): void
    {
        if ($actor->userId === $id) {
            throw OrgException::invalid([], '不能删除你自己');
        }
        try {
            $this->connection->transactional(function () use ($id, $actor, $requestId, $ip, $device): void {
                $this->lockActiveSuperUsers();
                $row = $this->authorization->lockUser($id);
                $this->authorization->assertWriteWithinActor($row, $actor);
                if ($this->truthy($row['is_super'] ?? false)) {
                    throw OrgException::invalid([], ErrorText::detail('user_super_delete_forbidden'));
                }
                $this->assertSuperTargetWritable($row, $actor, 'delete');
                $this->guardLastAdminLocked($row, $id, false);
                $nickname = OrgSql::str($row['nickname'] ?? null);
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET delete_time = CURRENT_TIMESTAMP, dept_id = NULL, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = ? AND delete_time IS NULL',
                    [$id],
                );
                $leaderRows = $this->connection->fetchAllAssociative(
                    'SELECT id, version FROM sand_system_dept WHERE leader_id = ? FOR UPDATE',
                    [$id],
                );
                foreach ($leaderRows as $leaderRow) {
                    if (OrgSql::int($leaderRow['version'] ?? null) >= PHP_INT_MAX) {
                        throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_exhausted')]]);
                    }
                    $affected = $this->connection->executeStatement(
                        'UPDATE sand_system_dept SET leader_id = NULL, version = version + 1, update_time = CURRENT_TIMESTAMP'
                        . ' WHERE id = :dept_id AND version = :expected_version',
                        [
                            'dept_id' => OrgSql::int($leaderRow['id'] ?? null),
                            'expected_version' => OrgSql::int($leaderRow['version'] ?? null),
                        ],
                    );
                    if ($affected !== 1) {
                        throw OrgException::stale();
                    }
                }
                $this->revokeSessions($id, 'user_deleted');
                $this->audit->record($actor, 'user', 'delete', '删除了用户' . $nickname, 'user', (string) $id, $nickname, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'delete', 'user', (string) $id, ErrorText::detail('audit_user_fallback_label'), $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }
    }

    public function setStatus(int $id, int $status, OrgActor $actor, string $requestId, ?string $ip, ?string $device, bool $confirmed = false): void
    {
        if ($actor->userId === $id && $status === 2) {
            throw OrgException::invalid([], '不能停用你自己');
        }
        try {
            $this->connection->transactional(function () use ($id, $status, $actor, $requestId, $ip, $device): void {
                $this->lockActiveSuperUsers();
                $row = $this->authorization->lockUser($id);
                $this->authorization->assertWriteWithinActor($row, $actor);
                $this->assertSuperTargetWritable($row, $actor, 'update');
                if ($status === 2) {
                    $this->guardLastAdminLocked($row, $id, false);
                }
                if ($this->truthy($row['is_super'] ?? false)) {
                    $this->sudo->assertActive($actor);
                }
                $nickname = OrgSql::str($row['nickname'] ?? null);
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET status = :status, update_time = CURRENT_TIMESTAMP, updated_by = :by WHERE id = :id',
                    ['status' => $status, 'by' => $actor->writerId(), 'id' => $id],
                );
                if ($status === 2) {
                    $this->revokeSessions($id, 'user_disabled');
                }
                $verb = $status === 2 ? '停用了用户' : '启用了用户';
                $this->audit->record($actor, 'user', 'update', $verb . $nickname, 'user', (string) $id, $nickname, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'update', 'user', (string) $id, ErrorText::detail('audit_user_fallback_label'), $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }
    }

    /** @return list<array<string, mixed>> */
    public function disableCheck(int $id, ?OrgActor $actor = null): array
    {
        $this->pinPrimaryForScope($actor);
        $row = $this->requireAlive($id);
        if ($actor !== null) {
            $this->assertUserInScope($row, $actor);
        }

        return [];
    }

    public function resetPassword(int $id, string $password, OrgActor $actor, string $requestId, ?string $ip, ?string $device, bool $confirmed = false): void
    {
        if (mb_strlen($password) < 6) {
            throw OrgException::invalid(['password' => ['密码太短了，至少要 6 位']]);
        }
        self::assertNotWeak($password, 'password');
        try {
            $this->connection->transactional(function () use ($id, $password, $actor, $requestId, $ip, $device): void {
                $this->lockActiveSuperUsers();
                $row = $this->authorization->lockUser($id);
                $this->authorization->assertWriteWithinActor($row, $actor);
                $this->assertSuperTargetWritable($row, $actor, 'reset-password');
                $this->sudo->assertActive($actor);
                $hash = $this->hashPassword($password);
                $nickname = OrgSql::str($row['nickname'] ?? null);
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET password_hash = :hash, password_policy_tier = \'temp\','
                    . ' must_change_password = true, must_change_reason = \'temp\', password_changed_time = CURRENT_TIMESTAMP,'
                    . ' update_time = CURRENT_TIMESTAMP, updated_by = :by WHERE id = :id',
                    ['hash' => $hash, 'by' => $actor->writerId(), 'id' => $id],
                );
                $this->revokeSessions($id, 'password_reset');
                $this->audit->record($actor, 'user', 'reset-password', '重置了用户' . $nickname . '的密码', 'user', (string) $id, $nickname, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'reset-password', 'user', (string) $id, ErrorText::detail('audit_user_fallback_label'), $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }
    }

    /** @param list<int> $roleIds */
    public function assignRoles(int $id, array $roleIds, OrgActor $actor, string $requestId, ?string $ip, ?string $device, bool $confirmed = false): void
    {
        if ($roleIds === []) {
            throw OrgException::invalid(['role_ids' => ['请至少选一个角色']]);
        }
        try {
            $this->connection->transactional(function () use ($id, $roleIds, $actor, $requestId, $ip, $device): void {
                $this->lockActiveSuperUsers();
                $row = $this->authorization->lockUser($id);
                $deptId = ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']);
                if ($deptId === null) {
                    throw OrgException::deptNotFound();
                }
                $beforeRoleIds = $this->authorization->roleIdsForUser($id);
                $this->authorization->assertWriteWithinActor($row, $actor, $roleIds, $deptId);
                $this->assertRefs($deptId, null, $roleIds, $deptId, null, $beforeRoleIds);
                $flags = $this->flagsForRoles($roleIds);
                $stillEnabled = OrgSql::int($row['status'] ?? 1) === 1;
                $this->guardLastAdminLocked($row, $id, $stillEnabled && $flags['is_super']);
                if ($actor->userId === $id && $this->truthy($row['is_super'] ?? false) && !$flags['is_super']) {
                    throw OrgException::invalid([], ErrorText::detail('user_self_super_demote_forbidden'));
                }
                $this->assertSuperTargetWritable($row, $actor, 'assign-role');
                $this->sudo->assertActive($actor);
                $nickname = OrgSql::str($row['nickname'] ?? null);
                $this->replaceRoles($id, $roleIds);
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET is_super = :is_super, is_admin = :is_admin, authz_version = authz_version + 1,'
                    . ' update_time = CURRENT_TIMESTAMP WHERE id = :id',
                    [
                        'is_super' => ($flags['is_super'] ? 1 : 0),
                        'is_admin' => ($flags['is_admin'] ? 1 : 0),
                        'id' => $id,
                    ],
                );
                $this->revokeSessions($id, 'kicked');
                $this->audit->record($actor, 'user', 'assign-role', '调整了用户' . $nickname . '的角色', 'user', (string) $id, $nickname, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'assign-role', 'user', (string) $id, ErrorText::detail('audit_user_fallback_label'), $requestId, $ip, $device);
            }
            OrgDbMap::map($error);
        }
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{task_id: string, state: string}
     */
    public function export(array $filters, OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $by = $actor->writerId();
        if ($by === null) {
            throw OrgException::unauthenticated();
        }
        $payload = json_encode([
            'keyword' => $filters['keyword'] ?? null,
            'status' => $filters['status'] ?? null,
            'dept_id' => $filters['dept_id'] ?? null,
            'role_id' => $filters['role_id'] ?? null,
            'post_id' => $filters['post_id'] ?? null,
        ], JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            $payload = '{}';
        }
        $csv = $this->exportCsv($filters, $actor);
        try {
            $this->sudo->assertActive($actor);
        } catch (OrgException $error) {
            $this->recordDenied($error, $actor, 'export', 'task', 'new', ErrorText::detail('audit_user_export_label'), $requestId, $ip, $device);
            throw $error;
        }
        $dialect = $this->dialect();
        $storageKey = null;
        try {
            return $this->connection->transactional(function () use ($csv, $by, $payload, $dialect, $actor, $requestId, $ip, $device, &$storageKey): array {
                $this->sudo->assertActive($actor);
                $written = UserExportFile::writeDetailed($this->connection, $csv, $by);
                $fileId = $written['file_id'];
                $storageKey = $written['storage_key'];
                $result = json_encode(['file_id' => (string) $fileId], JSON_UNESCAPED_UNICODE);
                // public_id 由库默认值生成；uuid 在 PG 经驱动读出即为文本，与回读列同形
                $params = ['payload' => $payload, 'result' => is_string($result) ? $result : '{}', 'by' => $by];
                $idColumn = '';
                $idValue = '';
                $idPolicy = LegacyIdPolicy::current();
                if ($idPolicy->useExplicitId(
                    LegacyIdPolicy::TABLE_TASK_RUN,
                    LegacyIdPolicy::WRITER_USER_EXPORT_TASK,
                    $dialect->isMysql(),
                )) {
                    // 兼容期保留 UserService 在 MySQL 的既有雪花写点；其他任务 writer 仍走默认取号。
                    $params['id'] = $idPolicy->nextFor(LegacyIdPolicy::TABLE_TASK_RUN, LegacyIdPolicy::WRITER_USER_EXPORT_TASK, $dialect->isMysql());
                    $idColumn = 'id, ';
                    $idValue = ':id, ';
                }
                $inserted = $dialect->insertAndReturn(
                    $this->connection,
                    'INSERT INTO sand_system_task_run (' . $idColumn . 'type, payload, state, stage, progress, result, created_by, start_time, finish_time)'
                    . ' VALUES (' . $idValue . '\'user.export\', ' . $dialect->jsonParameter(':payload') . ', \'succeeded\', \'已完成\', 100, '
                    . $dialect->jsonParameter(':result') . ', :by, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                    $params,
                    'sand_system_task_run',
                    ['public_id'],
                );
                $publicId = OrgSql::str($inserted['public_id'] ?? null);
                $this->audit->record($actor, 'user', 'export', '导出了用户列表', 'task', $publicId, '用户列表', $requestId, $ip, $device);

                return ['task_id' => $publicId, 'state' => 'succeeded'];
            });
        } catch (\Throwable $error) {
            if ($storageKey !== null) {
                try {
                    \Sandadmin\Infra\File\LocalFileStorage::open(UserExportFile::root())->delete($storageKey);
                } catch (\Throwable $cleanupError) {
                    error_log('用户导出补偿清理失败 ' . $cleanupError::class . ': ' . $cleanupError->getMessage());
                }
            }
            if ($error instanceof OrgException) {
                $this->recordDenied($error, $actor, 'export', 'task', 'new', ErrorText::detail('audit_user_export_label'), $requestId, $ip, $device);
            }
            throw $error;
        }
    }

    /** @param array<string, mixed> $filters */
    private function exportCsv(array $filters, OrgActor $actor): string
    {
        $lines = ["\xEF\xBB\xBF" . '姓名,手机,登录账号,部门,岗位,状态'];
        $items = [];
        $page = 1;
        do {
            $query = $filters;
            $query['page'] = $page;
            $query['page_size'] = 100;
            $found = $this->search($query, $actor);
            $items = $found['items'];
            foreach ($items as $item) {
                $status = ($item['status'] ?? '') === 'enabled' ? '已启用' : '已停用';
                $lines[] = implode(',', [
                    CsvCellCodec::encode(is_string($item['nickname'] ?? null) ? $item['nickname'] : ''),
                    CsvCellCodec::encode(is_string($item['phone'] ?? null) ? $item['phone'] : ''),
                    CsvCellCodec::encode(is_string($item['username'] ?? null) ? $item['username'] : ''),
                    CsvCellCodec::encode(is_string($item['dept_name'] ?? null) ? $item['dept_name'] : ''),
                    CsvCellCodec::encode(is_string($item['post_name'] ?? null) ? $item['post_name'] : ''),
                    CsvCellCodec::encode($status),
                ]);
            }
            $page++;
        } while (count($items) === 100 && $page <= 100);

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array{items: list<array<string, mixed>>}
     */
    public function options(?string $keyword, ?int $deptId, ?OrgActor $actor = null): array
    {
        $this->pinPrimaryForScope($actor);
        $where = ['u.delete_time IS NULL'];
        $params = [];
        if ($actor !== null) {
            [$scopeWhere, $scopeParams] = $this->visibleUserClause($actor);
            if ($scopeWhere !== null) {
                $where[] = $scopeWhere;
                $params += $scopeParams;
            }
        }
        if ($keyword !== null && $keyword !== '') {
            $dialect = $this->dialect();
            $where[] = '(' . $dialect->likeInsensitive('u.nickname', ':kw')
                . ' OR ' . $dialect->likeInsensitive('u.phone', ':kw')
                . ' OR ' . $dialect->likeInsensitive('u.username', ':kw') . ')';
            $params['kw'] = '%' . $dialect->escapeLike($keyword) . '%';
        }
        if ($deptId !== null) {
            $where[] = 'u.dept_id = :dept';
            $params['dept'] = $deptId;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT u.id, u.nickname, u.dept_id, d.name AS dept_name, u.status'
            . ' FROM sand_system_user u LEFT JOIN sand_system_dept d ON d.id = u.dept_id'
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY u.id',
            $params,
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (string) OrgSql::int($row['id'] ?? null),
                'nickname' => OrgSql::str($row['nickname'] ?? null),
                'avatar' => null,
                'dept_id' => (string) OrgSql::int($row['dept_id'] ?? null),
                'dept_name' => ($row['dept_name'] ?? null) === null ? null : OrgSql::str($row['dept_name']),
                'status' => OrgSql::statusName(OrgSql::int($row['status'] ?? 1)),
            ];
        }

        return ['items' => $items];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{username: ?string, phone: string, nickname: string, email: ?string, dept_id: int, post_id: ?int, role_ids: list<int>, status: int, password: ?string}
     */
    private function draft(array $body, bool $withPassword): array
    {
        $nickname = OrgInput::requiredText($body, 'nickname');
        if (mb_strlen($nickname) > 20) {
            throw OrgException::invalid(['nickname' => ['姓名最多 20 个字']]);
        }
        $phone = OrgInput::requiredText($body, 'phone');
        if (preg_match('/^1[0-9]{10}$/', $phone) !== 1) {
            throw OrgException::invalid(['phone' => ['手机号要 11 位数字，请检查后再填']]);
        }
        $username = OrgInput::optionalText($body, 'username');
        if ($username !== null && preg_match('/^[A-Za-z0-9_]{4,20}$/', $username) !== 1) {
            throw OrgException::invalid(['username' => ['登录账号只能用字母、数字和下划线，4 到 20 位']]);
        }
        if ($username !== null && preg_match('/^[0-9]{11}$/', $username) === 1 && $username !== $phone) {
            throw OrgException::invalid(['username' => ['纯数字登录账号必须是本人手机号']]);
        }
        $email = OrgInput::optionalText($body, 'email');
        if ($email !== null && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email) !== 1) {
            throw OrgException::invalid(['email' => ['邮箱格式不对，例如 name@company.com']]);
        }
        $password = null;
        if ($withPassword) {
            $password = OrgInput::requiredText($body, 'password');
            if (mb_strlen($password) < 6) {
                throw OrgException::invalid(['password' => ['密码太短了，至少要 6 位']]);
            }
            self::assertNotWeak($password, 'password');
        }
        $roleIds = OrgInput::idList($body, 'role_ids', true);
        if ($roleIds === []) {
            throw OrgException::invalid(['role_ids' => ['请至少选一个角色']]);
        }

        return [
            'username' => $username,
            'phone' => $phone,
            'nickname' => $nickname,
            'email' => $email,
            'dept_id' => OrgInput::requiredId($body, 'dept_id'),
            'post_id' => OrgInput::optionalId($body, 'post_id'),
            'role_ids' => $roleIds,
            'status' => OrgInput::status($body, 1),
            'password' => $password,
        ];
    }

    /** @param array<string, mixed> $row */
    private function assertUserInScope(array $row, OrgActor $actor): void
    {
        if ($actor->isSuper || OrgSql::int($row['id'] ?? null) === $actor->userId) {
            return;
        }
        $deptIds = $this->scopes->actorDeptIds($actor);
        if ($deptIds === null) {
            return;
        }
        $deptId = ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']);
        if ($deptId === null || !in_array($deptId, $deptIds, true)) {
            throw OrgException::denied();
        }
    }

    /** 操作超管账号的写动作只允许超管发起。
     *
     * @param array<string, mixed> $row
     */
    private function assertSuperTargetWritable(array $row, OrgActor $actor, string $action): void
    {
        if (!$this->truthy($row['is_super'] ?? false)) {
            return;
        }
        if ($action === 'delete' || !$actor->isSuper) {
            throw OrgException::denied();
        }
    }

    /** @return array{?string, array<string, int>} */
    private function visibleUserClause(OrgActor $actor): array
    {
        $deptIds = $this->scopes->actorDeptIds($actor);
        if ($deptIds === null) {
            return [null, []];
        }
        $clauses = ['u.id = :scope_actor'];
        if ($deptIds !== []) {
            $clauses[] = 'u.dept_id IN (' . implode(',', $deptIds) . ')';
        }

        return ['(' . implode(' OR ', $clauses) . ')', ['scope_actor' => $actor->userId]];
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
            ErrorCodeRegistry::PERMISSION_DENIED,
            ErrorCodeRegistry::SUDO_REQUIRED,
            ErrorCodeRegistry::SYSTEM_ROLE_READONLY,
            ErrorCodeRegistry::SELF_LOCKOUT,
        ], true)) {
            return;
        }
        try {
            $this->audit->record(
                $actor,
                'user',
                $action,
                ErrorText::detail('audit_user_denied'),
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
            error_log('用户越权拒绝审计失败 ' . $auditError::class . ': ' . $auditError->getMessage());
        }
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    /**
     * 校验组织引用。已经挂在用户身上的停用部门/岗位/角色允许保留，
     * 但新分配必须指向启用项，避免接口绕过下拉限制继续扩大停用配置的使用面。
     *
     * @param list<int> $roleIds
     * @param list<int> $keptRoleIds
     */
    private function assertRefs(int $deptId, ?int $postId, array $roleIds, ?int $keptDeptId = null, ?int $keptPostId = null, array $keptRoleIds = []): void
    {
        $deptStatus = $this->connection->fetchOne('SELECT status FROM sand_system_dept WHERE id = ?', [$deptId]);
        if ($deptStatus === false || $deptStatus === null) {
            throw OrgException::deptNotFound();
        }
        if (OrgSql::int($deptStatus) !== 1 && $deptId !== $keptDeptId) {
            throw OrgException::invalid(['dept_id' => [ErrorText::detail('org_dept_disabled_assign')]]);
        }
        if ($postId !== null) {
            $postStatus = $this->connection->fetchOne('SELECT status FROM sand_system_post WHERE id = ?', [$postId]);
            if ($postStatus === false || $postStatus === null) {
                throw OrgException::postNotFound();
            }
            if (OrgSql::int($postStatus) !== 1 && $postId !== $keptPostId) {
                throw OrgException::invalid(['post_id' => [ErrorText::detail('org_post_disabled_assign')]]);
            }
        }
        if ($roleIds === []) {
            return;
        }
        $uniqueRoleIds = array_values(array_unique($roleIds));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, status FROM sand_system_role WHERE id IN (' . implode(',', $uniqueRoleIds) . ')',
        );
        if (count($rows) !== count($uniqueRoleIds)) {
            throw OrgException::roleNotFound();
        }
        $kept = [];
        foreach ($keptRoleIds as $roleId) {
            $kept[$roleId] = true;
        }
        foreach ($rows as $row) {
            $roleId = OrgSql::int($row['id'] ?? null);
            if (OrgSql::int($row['status'] ?? 1) !== 1 && !isset($kept[$roleId])) {
                throw OrgException::invalid(['role_ids' => [ErrorText::detail('org_role_disabled_assign')]]);
            }
        }
    }

    /**
     * @param list<int> $roleIds
     *
     * @return array{is_super: bool, is_admin: bool}
     */
    private function flagsForRoles(array $roleIds): array
    {
        if ($roleIds === []) {
            return ['is_super' => false, 'is_admin' => false];
        }
        $in = implode(',', $roleIds);
        $super = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE is_super AND status = 1 AND id IN (' . $in . ')',
        ));
        $admin = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission rp'
            . ' JOIN sand_system_role r ON r.id = rp.role_id AND r.status = 1'
            . ' WHERE rp.role_id IN (' . $in . ')'
            . ' AND rp.permission_code IN (\'' . implode('\',\'', self::ADMIN_CODES) . '\')',
        ));

        return ['is_super' => $super > 0, 'is_admin' => $super > 0 || $admin > 0];
    }

    /**
     * @param array{username: ?string, phone: string, nickname: string, email: ?string, dept_id: int, post_id: ?int, role_ids: list<int>, status: int, password: ?string} $draft
     */
    private function insertUser(array $draft, bool $isSuper, bool $isAdmin, int $by): int
    {
        $password = $draft['password'] ?? '';
        if ($password === '') {
            throw OrgException::invalid(['password' => ['请填写临时密码']]);
        }
        // execute 数组恒字符串绑定；布尔列统一写 0/1，PostgreSQL 与 MySQL 都接受。
        $inserted = $this->dialect()->insertAndReturn(
            $this->connection,
            'INSERT INTO sand_system_user (username, phone, nickname, email, dept_id, post_id, password_hash,'
            . ' password_policy_tier, must_change_password, must_change_reason, is_super, is_admin, status, created_by, updated_by)'
            . ' VALUES (:username, :phone, :nickname, :email, :dept_id, :post_id, :password_hash,'
            . ' \'temp\', true, \'temp\', :is_super, :is_admin, :status, :by, :by)',
            [
                'username' => $draft['username'],
                'phone' => $draft['phone'],
                'nickname' => $draft['nickname'],
                'email' => $draft['email'],
                'dept_id' => $draft['dept_id'],
                'post_id' => $draft['post_id'],
                'password_hash' => $this->hashPassword($password),
                'is_super' => ($isSuper ? 1 : 0),
                'is_admin' => ($isAdmin ? 1 : 0),
                'status' => $draft['status'],
                'by' => $by > 0 ? $by : null,
            ],
            'sand_system_user',
            ['id'],
        );

        return OrgSql::int($inserted['id'] ?? null);
    }

    /** @param list<int> $roleIds */
    private function replaceRoles(int $userId, array $roleIds): void
    {
        $this->connection->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = ?', [$userId]);
        foreach (array_unique($roleIds) as $roleId) {
            $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        }
    }

    private function revokeSessions(int $userId, string $reason): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = :reason'
            . ' WHERE user_id = :id AND revoked_time IS NULL',
            ['reason' => $reason, 'id' => $userId],
        );
    }

    /** 签发绝对时限内有效的新会话；ip 取不出合法值时写 0.0.0.0，会话表里不留空。 */
    public function issueSession(int $userId, string $token, ?string $ip, ?string $device): void
    {
        $address = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
        $dialect = $this->dialect();
        $params = [
            'user' => $userId,
            'hash' => hash('sha256', $token),
            'ip' => $address,
            'device' => $device === null ? '' : mb_substr($device, 0, 64),
        ];
        $idColumn = '';
        $idValue = '';
        $idPolicy = LegacyIdPolicy::current();
        if ($idPolicy->useExplicitId(LegacyIdPolicy::TABLE_SESSION, 'Sandadmin\\Module\\Org\\UserService::issueSession', $dialect->isMysql())) {
            $params['id'] = $idPolicy->nextFor(LegacyIdPolicy::TABLE_SESSION, 'Sandadmin\\Module\\Org\\UserService::issueSession', $dialect->isMysql());
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_session (' . $idColumn . 'user_id, token_hash, auth_method, ip, device_label, expire_time)'
            . ' VALUES (' . $idValue . ':user, :hash, \'password\', :ip, :device, CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(SessionPolicy::absoluteSeconds(), 'second') . ')',
            $params,
        );
    }

    /** 所有可能改写超管边界的写共用同一份活跃超管行锁，并发降权会串行后再计数。 */
    private function lockActiveSuperUsers(): void
    {
        OrgWriteLock::acquire($this->connection);
    }

    /** @param array<string, mixed> $row */
    private function guardLastAdminLocked(array $row, int $userId, bool $remainsActiveSuper): void
    {
        if ($remainsActiveSuper) {
            return;
        }
        $isSuper = ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 't' || ($row['is_super'] ?? null) === 1 || ($row['is_super'] ?? null) === '1';
        $enabled = OrgSql::int($row['status'] ?? 2) === 1;
        if (!$isSuper || !$enabled) {
            return;
        }
        $others = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL AND id <> ?',
            [$userId],
        ));
        if ($others === 0) {
            throw OrgException::lastAdmin();
        }
    }

    /** @return array<string, mixed> */
    private function requireAlive(int $id): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, u.username, u.nickname, u.phone, u.email, u.avatar_file_id, u.dept_id,'
            . ' d.name AS dept_name, u.post_id, p.name AS post_name, u.status, u.is_admin, u.is_super,'
            . ' u.must_change_password, u.last_login_time, u.create_time, u.password_changed_time'
            . ' FROM sand_system_user u'
            . ' LEFT JOIN sand_system_dept d ON d.id = u.dept_id'
            . ' LEFT JOIN sand_system_post p ON p.id = u.post_id'
            . ' WHERE u.id = ? AND u.delete_time IS NULL',
            [$id],
        );
        if ($row === false) {
            throw OrgException::userNotFound();
        }

        return $row;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array{ids: list<int>, names: list<string>}>
     */
    private function rolesForUsers(array $ids): array
    {
        $map = [];
        if ($ids === []) {
            return $map;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ur.user_id, r.id AS role_id, r.name FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id IN (' . implode(',', $ids) . ') ORDER BY r.id',
        );
        foreach ($rows as $row) {
            $userId = OrgSql::int($row['user_id'] ?? null);
            if (!isset($map[$userId])) {
                $map[$userId] = ['ids' => [], 'names' => []];
            }
            $map[$userId]['ids'][] = OrgSql::int($row['role_id'] ?? null);
            $map[$userId]['names'][] = OrgSql::str($row['name'] ?? null);
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int> $roleIds
     * @param list<string> $roleNames
     *
     * @return array<string, mixed>
     */
    private function listItem(array $row, array $roleIds, array $roleNames): array
    {
        $isSuper = ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 't' || ($row['is_super'] ?? null) === 1 || ($row['is_super'] ?? null) === '1';
        $isAdmin = ($row['is_admin'] ?? null) === true || ($row['is_admin'] ?? null) === 't' || ($row['is_admin'] ?? null) === 1 || ($row['is_admin'] ?? null) === '1';
        $mustChange = ($row['must_change_password'] ?? null) === true || ($row['must_change_password'] ?? null) === 't' || ($row['must_change_password'] ?? null) === 1 || ($row['must_change_password'] ?? null) === '1';
        $roleIdText = [];
        foreach ($roleIds as $roleId) {
            $roleIdText[] = (string) $roleId;
        }
        $postId = $row['post_id'] ?? null;

        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'username' => ($row['username'] ?? null) === null ? null : OrgSql::str($row['username']),
            'nickname' => OrgSql::str($row['nickname'] ?? null),
            'avatar' => null,
            'avatar_file_id' => ($row['avatar_file_id'] ?? null) === null ? null : (string) OrgSql::int($row['avatar_file_id']),
            'phone' => OrgSql::str($row['phone'] ?? null),
            'email' => ($row['email'] ?? null) === null ? null : OrgSql::str($row['email']),
            'status' => OrgSql::statusName(OrgSql::int($row['status'] ?? 1)),
            'is_admin' => $isAdmin,
            'is_super' => $isSuper,
            'must_change_password' => $mustChange,
            'permissions' => $isSuper ? ['*'] : [],
            'dept_id' => (string) OrgSql::int($row['dept_id'] ?? null),
            'dept_name' => ($row['dept_name'] ?? null) === null ? null : OrgSql::str($row['dept_name']),
            'post_id' => $postId === null ? null : (string) OrgSql::int($postId),
            'post_name' => ($row['post_name'] ?? null) === null ? null : OrgSql::str($row['post_name']),
            'role_ids' => $roleIdText,
            'role_names' => $roleNames,
            'last_login_time' => OrgSql::time($row['last_login_time'] ?? null),
            'create_time' => OrgSql::time($row['create_time'] ?? null) ?? '',
        ];
    }

    /** @return list<string> */
    private function permissionCodes(int $userId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT rp.permission_code FROM sand_system_role_permission rp'
            . ' JOIN sand_system_user_role ur ON ur.role_id = rp.role_id'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' WHERE ur.user_id = ?',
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

    private function deptPath(int $deptId): ?string
    {
        if ($deptId <= 0) {
            return null;
        }
        $names = [];
        $current = $deptId;
        $guard = 0;
        while ($current > 0 && $guard < 32) {
            $row = $this->connection->fetchAssociative('SELECT name, parent_id FROM sand_system_dept WHERE id = ?', [$current]);
            if ($row === false) {
                break;
            }
            array_unshift($names, OrgSql::str($row['name'] ?? null));
            $parent = $row['parent_id'] ?? null;
            $current = $parent === null ? 0 : OrgSql::int($parent);
            $guard++;
        }

        return $names === [] ? null : implode(' / ', $names);
    }

    private static function invalidOldPassword(): OrgException
    {
        return OrgException::invalid(
            ['old_password' => ['当前密码不对，请再输一遍']],
            '当前密码不对，请再输一遍',
        );
    }

    private function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    /**
     * C-18：候选密码命中常用弱密码表即拒绝。只在明文期比对、不回显命中条目。
     * 词表由进程启动引导挂载；未挂载（开发环境降级）时本检查为空表放行。
     */
    private static function assertNotWeak(string $password, string $field): void
    {
        if (!self::forbidWeak()) {
            return;
        }
        if (WeakPasswordRuntime::isWeak($password)) {
            throw OrgException::invalid(
                [$field => ['密码太常见，请换一个']],
                '密码太常见，请换一个',
            );
        }
    }

    /** 弱密码检查开关唯一来源：config/security.php 的 forbid_weak，缺省常开。 */
    private static function forbidWeak(): bool
    {
        if (!function_exists('config')) {
            return true;
        }

        return (bool) config('plugin.sandadmin.security.forbid_weak', true);
    }

    private function page(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 1;
        }
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^[1-9]\d*$/', $raw) === 1) {
            return (int) $raw;
        }
        throw OrgException::invalid(['page' => ['页码不正确']]);
    }

    private function pageSize(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 20;
        }
        $size = null;
        if (is_int($raw)) {
            $size = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', $raw) === 1) {
            $size = (int) $raw;
        }
        if ($size === null || $size < 1 || $size > 100) {
            throw OrgException::invalid(['page_size' => ['每页条数要在 1 到 100 之间']]);
        }

        return $size;
    }

    private function queryStatus(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if ($raw === 'enabled') {
            return 1;
        }
        if ($raw === 'disabled') {
            return 2;
        }
        throw OrgException::invalid(['status' => ['状态不正确']]);
    }

    private function queryId(mixed $raw, string $key): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
            $id = (int) $raw;
            if ($id > 0) {
                return $id;
            }
        }
        throw OrgException::invalid([$key => ['编号不正确']]);
    }
}
