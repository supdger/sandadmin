<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Sandadmin\Application\Error\ErrorText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Auth\DataScopeConstraint;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Auth\WeakPasswordRuntime;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Tenancy\OrgMembershipStore;
use Sandadmin\Infra\File\CsvCellCodec;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * 用户管理写读。口令只以哈希落库，响应里不出现口令。
 * 停用前检查目前没有插件回调，清单为空。
 */
final class UserService
{
    /** @var list<string> 管理员高危码清单由契约 x-admin-permissions 派生 */
    private const ADMIN_CODES = PermissionRegistry::ADMIN_CODES;

    private ?SqlDialect $dialect = null;
    private readonly DataScopeResolver $scopes;
    private readonly AuthzVersionService $versions;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrgAudit $audit,
        private readonly OrgIdempotency $keys,
        ?DataScopeResolver $scopes = null,
        ?AuthzVersionService $versions = null,
    ) {
        $this->scopes = $scopes ?? new DataScopeResolver($connection);
        $this->versions = $versions ?? new AuthzVersionService($connection);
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
    public function search(array $query, OrgActor $actor): array
    {
        $page = $this->page($query['page'] ?? null);
        $pageSize = $this->pageSize($query['page_size'] ?? null);
        $keyword = is_string($query['keyword'] ?? null) ? trim((string) $query['keyword']) : '';
        $status = $this->queryStatus($query['status'] ?? null);
        $deptId = $this->queryId($query['dept_id'] ?? null, 'dept_id');
        $roleId = $this->queryId($query['role_id'] ?? null, 'role_id');
        $postId = $this->queryId($query['post_id'] ?? null, 'post_id');
        $deptIds = $deptId === null ? [] : $this->deptAndChildren($deptId);

        $scope = $this->scopes->resolveForActor($actor)->buildCondition('u.id', 'u.dept_id');
        $where = ['u.delete_time IS NULL', $scope->sql];
        $params = $scope->params;
        $types = $scope->types;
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
            $where[] = 'u.dept_id IN (:filter_dept_ids)';
            $params['filter_dept_ids'] = $deptIds;
            $types['filter_dept_ids'] = ArrayParameterType::INTEGER;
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
            $types,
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
            array_merge($types, ['lim' => ParameterType::INTEGER, 'off' => ParameterType::INTEGER]),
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
        $this->assertRefs($draft['dept_id'], $draft['post_id'], $draft['role_ids']);
        $this->assertDeptVisible($draft['dept_id'], $actor);
        try {
            return $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'user.create', $body, function () use ($draft, $actor, $requestId, $ip, $device): array {
                $this->lockRoles();
                $this->assertRefs($draft['dept_id'], $draft['post_id'], $draft['role_ids'], true);
                $currentActor = $this->revalidateActor(0, $actor, PermissionRegistry::USER_CREATE);
                $this->assertDeptVisible($draft['dept_id'], $currentActor);
                $currentFlags = $this->flagsForRoles($draft['role_ids']);
                $this->assertGrantableRoles($draft['role_ids'], $currentActor);
                $this->assertSudo($currentFlags['is_super'], $currentActor);
                $scopeBeforeGrant = $this->scopes->resolveForActor($currentActor);
                $createdId = $this->insertUser($draft, $currentFlags['is_super'], $currentFlags['is_admin'], $currentActor->userId);
                $this->replaceRoles($createdId, $draft['role_ids']);
                $this->assertGrantScope($createdId, $scopeBeforeGrant);
                $this->audit->record(
                    $currentActor,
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

                return $this->show($createdId, $currentActor);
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
        $before = $this->requireAlive($id);
        $this->assertVisible($before, $actor);
        $draft = $this->draft($body, false);
        $draft['status'] = OrgInput::keptStatus($body, OrgSql::int($before['status'] ?? 1));
        $this->assertRefs($draft['dept_id'], $draft['post_id'], $draft['role_ids']);
        $this->assertDeptVisible($draft['dept_id'], $actor);
        $flags = $this->flagsForRoles($draft['role_ids']);
        $this->guardLastAdmin($id, $draft['status'] === 1 && $flags['is_super']);
        if ($actor->userId === $id && $draft['status'] === 2) {
            throw OrgException::invalid([], ErrorText::detail('self_disable'));
        }
        $contactChanged = ($before['username'] ?? null) !== $draft['username']
            || ($before['phone'] ?? null) !== $draft['phone']
            || ($before['email'] ?? null) !== $draft['email'];
        try {
            $this->connection->transactional(function () use ($id, $draft, $actor, $before, $contactChanged, $requestId, $ip, $device): void {
                $this->lockRoles();
                $this->assertRefs($draft['dept_id'], $draft['post_id'], $draft['role_ids'], true);
                $currentActor = $this->revalidateActor($id, $actor, PermissionRegistry::USER_UPDATE);
                $current = $this->requireAlive($id);
                $this->assertVisible($current, $currentActor);
                $this->assertDeptVisible($draft['dept_id'], $currentActor);
                $flags = $this->flagsForRoles($draft['role_ids']);
                $this->assertGrantableRoles($draft['role_ids'], $currentActor);
                $this->assertSudo($this->isTruthy($current['is_super'] ?? null) || $flags['is_super'], $currentActor);
                $this->guardLastAdmin($id, $draft['status'] === 1 && $flags['is_super']);
                if ($currentActor->userId === $id && $draft['status'] === 2) {
                    throw OrgException::invalid([], ErrorText::detail('self_disable'));
                }
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET username = :username, phone = :phone, nickname = :nickname,'
                    . ' email = :email, dept_id = :dept_id, post_id = :post_id, status = :status,'
                    . ' is_super = :is_super, is_admin = :is_admin, contact_version = contact_version + :contact_step,'
                    . ' updated_by = :by, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = :id AND delete_time IS NULL',
                    [
                        'username' => $draft['username'],
                        'phone' => $draft['phone'],
                        'nickname' => $draft['nickname'],
                        'email' => $draft['email'],
                        'dept_id' => $draft['dept_id'],
                        'post_id' => $draft['post_id'],
                        'status' => $draft['status'],
                        'is_super' => (int) $this->dialect()->booleanValue($flags['is_super']),
                        'is_admin' => (int) $this->dialect()->booleanValue($flags['is_admin']),
                        'contact_step' => $contactChanged ? 1 : 0,
                        'by' => $currentActor->writerId(),
                        'id' => $id,
                    ],
                );
                $scopeBeforeGrant = $this->scopes->resolveForActor($currentActor);
                $this->replaceRoles($id, $draft['role_ids']);
                $this->assertGrantScope($id, $scopeBeforeGrant);
                $this->restrictMfaSessions($id);
                $this->versions->bumpUsers([$id], AuthzVersionService::CAUSE_USER_ROLES_CHANGED);
                if ($contactChanged) {
                    $this->revokeRecoveryTickets($id);
                }
                if ($draft['status'] === 2) {
                    $this->revokeSessions($id, 'user_disabled');
                }
                $this->audit->record(
                    $currentActor,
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
        return (new PasswordPolicyService($this->connection))->policy($id);
    }

    /** 登录链或本人信息面每次进入时同步过期态；设置现读，不做进程内缓存。 */
    public function refreshPasswordExpiration(int $id): bool
    {
        return (new PasswordPolicyService($this->connection))->refreshExpiration($id);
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
        $this->requireAlive($id);
        $before = $this->connection->fetchAssociative(
            'SELECT password_hash FROM sand_system_user WHERE id = :id AND delete_time IS NULL',
            ['id' => $id],
        );
        if ($before === false) {
            throw OrgException::userNotFound();
        }
        $currentHash = is_string($before['password_hash'] ?? null) ? $before['password_hash'] : '';
        $oldPasswordMessage = '当前密码不对，请再输一遍';
        if ($currentHash === '' || !password_verify($oldPassword, $currentHash)) {
            throw OrgException::invalid(
                ['old_password' => [$oldPasswordMessage]],
                $oldPasswordMessage,
            );
        }
        $policy = new PasswordPolicyService($this->connection);
        $policy->assertNewPassword($id, $newPassword);
        $hash = $this->hashPassword($newPassword);
        $token = bin2hex(random_bytes(32));
        $this->connection->transactional(function () use ($id, $currentHash, $oldPasswordMessage, $hash, $token, $ip, $device, $policy): void {
            $row = $this->connection->fetchAssociative(
                'SELECT password_hash, status FROM sand_system_user WHERE id = :id AND delete_time IS NULL FOR UPDATE',
                ['id' => $id],
            );
            if ($row === false) {
                throw OrgException::userNotFound();
            }
            $lockedHash = is_string($row['password_hash'] ?? null) ? $row['password_hash'] : '';
            if ($lockedHash === '' || !hash_equals($lockedHash, $currentHash) || OrgSql::int($row['status'] ?? 2) !== 1) {
                throw OrgException::invalid(
                    ['old_password' => [$oldPasswordMessage]],
                    $oldPasswordMessage,
                );
            }
            $changed = $this->connection->executeStatement(
                'UPDATE sand_system_user SET password_hash = :hash, password_policy_tier = :tier,'
                . ' must_change_password = false, must_change_reason = NULL, password_changed_time = CURRENT_TIMESTAMP,'
                . ' update_time = CURRENT_TIMESTAMP'
                . ' WHERE id = :id AND delete_time IS NULL',
                ['hash' => $hash, 'tier' => $this->holdsAdminTier($id) ? 'admin' : 'normal', 'id' => $id],
            );
            if ($changed !== 1) {
                throw OrgException::userNotFound();
            }
            $this->versions->bumpUsers([$id], AuthzVersionService::CAUSE_ACCOUNT_CHANGED);
            $policy->recordPassword($id, $hash, $currentHash);
            $this->revokeRecoveryTickets($id);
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
    /** @return array<string, mixed> */
    public function preferences(int $id): array
    {
        $this->requireAlive($id);
        $row = $this->connection->fetchAssociative(
            'SELECT theme, density, tabs_enabled, sider_open, locale, extra FROM sand_system_user_preference WHERE user_id = ?',
            [$id],
        );
        if (!is_array($row)) {
            return ['theme' => 'auto'];
        }
        $extra = $row['extra'] ?? null;
        $decoded = is_array($extra) ? $extra : (is_string($extra) && trim($extra) !== '' ? json_decode($extra, true) : []);
        $preferences = [];
        if (is_array($decoded) && !array_is_list($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $preferences[$key] = $value;
                }
            }
        }
        $preferences['theme'] = $this->preferenceThemeOut($row['theme'] ?? null);
        $preferences['density'] = is_string($row['density'] ?? null) ? $row['density'] : 'standard';
        $preferences['tabs_enabled'] = $this->truthy($row['tabs_enabled'] ?? null);
        $preferences['sider_open'] = $this->truthy($row['sider_open'] ?? true);
        $preferences['locale'] = is_string($row['locale'] ?? null) ? $row['locale'] : 'zh-CN';

        return $preferences;
    }

    /** @param array<string, mixed> $body */
    public function updatePreferences(int $id, array $body): null
    {
        $this->requireAlive($id);
        $next = array_merge($this->preferences($id), $body);
        $theme = $this->preferenceThemeIn($next['theme'] ?? 'auto');
        $density = is_string($next['density'] ?? null) ? $next['density'] : 'standard';
        if (!in_array($density, ['standard', 'compact'], true)) {
            throw OrgException::invalid(['density' => [\Sandadmin\Application\Error\ErrorText::detail('density_invalid')]], \Sandadmin\Application\Error\ErrorText::detail('density_invalid'));
        }
        $locale = is_string($next['locale'] ?? null) ? $next['locale'] : 'zh-CN';
        if (mb_strlen($locale) > 16) {
            throw OrgException::invalid(['locale' => [\Sandadmin\Application\Error\ErrorText::detail('locale_invalid')]], \Sandadmin\Application\Error\ErrorText::detail('locale_invalid'));
        }
        $extra = $next;
        unset($extra['theme'], $extra['density'], $extra['tabs_enabled'], $extra['sider_open'], $extra['locale']);
        $encoded = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 8192) {
            throw OrgException::invalid(['preferences' => [\Sandadmin\Application\Error\ErrorText::detail('preferences_too_long')]], \Sandadmin\Application\Error\ErrorText::detail('preferences_too_long'));
        }
        $mysql = $this->dialect()->isMysql();
        $tabs = $this->truthy($next['tabs_enabled'] ?? false) ? ($mysql ? 1 : 'true') : ($mysql ? 0 : 'false');
        $sider = $this->truthy($next['sider_open'] ?? true) ? ($mysql ? 1 : 'true') : ($mysql ? 0 : 'false');
        if ($mysql) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_user_preference (user_id, theme, density, tabs_enabled, sider_open, locale, extra) VALUES (?, ?, ?, ?, ?, ?, ?) AS new ON DUPLICATE KEY UPDATE theme = new.theme, density = new.density, tabs_enabled = new.tabs_enabled, sider_open = new.sider_open, locale = new.locale, extra = new.extra, update_time = CURRENT_TIMESTAMP',
                [$id, $theme, $density, $tabs, $sider, $locale, $encoded],
            );

            return null;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_user_preference (user_id, theme, density, tabs_enabled, sider_open, locale, extra) VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb)) ON CONFLICT (user_id) DO UPDATE SET theme = EXCLUDED.theme, density = EXCLUDED.density, tabs_enabled = EXCLUDED.tabs_enabled, sider_open = EXCLUDED.sider_open, locale = EXCLUDED.locale, extra = EXCLUDED.extra, update_time = CURRENT_TIMESTAMP',
            [$id, $theme, $density, $tabs, $sider, $locale, $encoded],
        );

        return null;
    }

    private function preferenceThemeOut(mixed $theme): string
    {
        return $theme === 'light' || $theme === 'dark' ? $theme : 'auto';
    }

    private function preferenceThemeIn(mixed $theme): string
    {
        if ($theme === 'light' || $theme === 'dark') {
            return $theme;
        }
        if ($theme === 'auto' || $theme === 'system' || $theme === null) {
            return 'system';
        }

        throw OrgException::invalid(['theme' => [\Sandadmin\Application\Error\ErrorText::detail('theme_invalid')]], \Sandadmin\Application\Error\ErrorText::detail('theme_invalid'));
    }

    /**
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
        $contactChanged = ($before['phone'] ?? null) !== $phone || ($before['email'] ?? null) !== $email;
        try {
            $this->connection->transactional(function () use ($id, $nickname, $phone, $email, $avatarId, $actor, $contactChanged, $requestId, $ip, $device): void {
                if ($avatarId !== null) {
                    $found = $this->connection->fetchOne(
                        'SELECT id FROM sand_system_file WHERE id = ? AND delete_time IS NULL FOR UPDATE',
                        [$avatarId],
                    );
                    if (!is_numeric($found)) {
                        throw OrgException::invalid(['avatar_file_id' => ['头像文件不存在']]);
                    }
                }
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET nickname = :nickname, phone = :phone, email = :email,'
                    . ' avatar_file_id = :avatar, contact_version = contact_version + :contact_step,'
                    . ' updated_by = :by, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = :id AND delete_time IS NULL',
                    [
                        'nickname' => $nickname,
                        'phone' => $phone,
                        'email' => $email,
                        'avatar' => $avatarId,
                        'contact_step' => $contactChanged ? 1 : 0,
                        'by' => $actor->writerId(),
                        'id' => $id,
                    ],
                );
                if ($contactChanged) {
                    $this->revokeRecoveryTickets($id);
                }
                $this->audit->record($actor, 'user', 'update', '保存了个人资料' . $nickname, 'user', (string) $id, $nickname, $requestId, $ip, $device);
            });
        } catch (\Throwable $error) {
            OrgDbMap::map($error);
        }

        return $this->profile($id);
    }

    /** @return array<string, mixed> */
    public function show(int $id, OrgActor $actor): array
    {
        $row = $this->requireAlive($id);
        $this->assertVisible($row, $actor);

        return $this->presentUser($row);
    }

    /** 当前登录人读取自己不属于数据范围判定；只允许 /me 传入已认证的本人编号。
     *
     * @return array<string, mixed>
     */
    public function showSelf(int $id): array
    {
        return $this->presentUser($this->requireAlive($id));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentUser(array $row): array
    {
        $id = OrgSql::int($row['id'] ?? null);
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

    public function remove(int $id, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        if ($actor->userId === $id) {
            throw OrgException::invalid([], '不能删除你自己');
        }
        $row = $this->requireAlive($id);
        $this->assertVisible($row, $actor);
        $this->guardLastAdmin($id, false);
        $nickname = OrgSql::str($row['nickname'] ?? null);
        $this->connection->transactional(function () use ($id, $actor, $nickname, $requestId, $ip, $device): void {
            $this->lockRoles();
            $currentActor = $this->revalidateActor($id, $actor, PermissionRegistry::USER_DELETE);
            $current = $this->requireAlive($id);
            $this->assertVisible($current, $currentActor);
            $this->assertSudo($this->isTruthy($current['is_super'] ?? null), $currentActor);
            $this->guardLastAdmin($id, false);
            $this->versions->bumpUsers([$id], AuthzVersionService::CAUSE_ACCOUNT_CHANGED);
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET delete_time = CURRENT_TIMESTAMP, dept_id = NULL, update_time = CURRENT_TIMESTAMP'
                . ' WHERE id = ? AND delete_time IS NULL',
                [$id],
            );
            $this->connection->executeStatement(
                'UPDATE sand_system_dept SET leader_id = NULL WHERE leader_id = ?',
                [$id],
            );
            $this->revokeSessions($id, 'user_deleted');
            $this->audit->record($currentActor, 'user', 'delete', '删除了用户' . $nickname, 'user', (string) $id, $nickname, $requestId, $ip, $device);
        });
    }

    public function setStatus(int $id, int $status, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        if ($actor->userId === $id && $status === 2) {
            throw OrgException::invalid([], ErrorText::detail('self_disable'));
        }
        $row = $this->requireAlive($id);
        $this->assertVisible($row, $actor);
        if ($status === 2) {
            $this->guardLastAdmin($id, false);
        }
        $nickname = OrgSql::str($row['nickname'] ?? null);
        $this->connection->transactional(function () use ($id, $status, $actor, $nickname, $requestId, $ip, $device): void {
            $this->lockRoles();
            $currentActor = $this->revalidateActor($id, $actor, PermissionRegistry::USER_UPDATE);
            $current = $this->requireAlive($id);
            $this->assertVisible($current, $currentActor);
            $this->assertSudo($this->isTruthy($current['is_super'] ?? null), $currentActor);
            if ($status === 2) {
                $this->guardLastAdmin($id, false);
            }
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET status = :status, update_time = CURRENT_TIMESTAMP, updated_by = :by WHERE id = :id',
                ['status' => $status, 'by' => $currentActor->writerId(), 'id' => $id],
            );
            $this->versions->bumpUsers([$id], AuthzVersionService::CAUSE_ACCOUNT_CHANGED);
            if ($status === 2) {
                $this->revokeSessions($id, 'user_disabled');
            }
            $verb = $status === 2 ? '停用了用户' : '启用了用户';
            $this->audit->record($currentActor, 'user', 'update', $verb . $nickname, 'user', (string) $id, $nickname, $requestId, $ip, $device);
        });
    }

    /** @return list<array<string, mixed>> */
    public function disableCheck(int $id): array
    {
        $this->requireAlive($id);

        return [];
    }

    public function resetPassword(int $id, string $password, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        if (mb_strlen($password) < 6) {
            throw OrgException::invalid(['password' => ['密码太短了，至少要 6 位']]);
        }
        self::assertNotWeak($password, 'password');
        $row = $this->requireAlive($id);
        $this->assertVisible($row, $actor);
        $nickname = OrgSql::str($row['nickname'] ?? null);
        $this->connection->transactional(function () use ($id, $password, $actor, $nickname, $requestId, $ip, $device): void {
            $this->lockRoles();
            $currentActor = $this->revalidateActor($id, $actor, PermissionRegistry::USER_RESET_PASSWORD);
            $current = $this->requireAlive($id);
            $this->assertVisible($current, $currentActor);
            $this->assertSudo($this->isTruthy($current['is_super'] ?? null), $currentActor);
            $locked = $this->connection->fetchAssociative(
                'SELECT password_hash FROM sand_system_user WHERE id = :id AND delete_time IS NULL FOR UPDATE',
                ['id' => $id],
            );
            if ($locked === false) {
                throw OrgException::userNotFound();
            }
            $policy = new PasswordPolicyService($this->connection);
            $policy->assertNotReused($id, $password, 'password');
            $currentHash = is_string($locked['password_hash'] ?? null) ? $locked['password_hash'] : null;
            $hash = $this->hashPassword($password);
            $changed = $this->connection->executeStatement(
                'UPDATE sand_system_user SET password_hash = :hash, password_policy_tier = \'temp\','
                . ' must_change_password = true, must_change_reason = \'temp\', password_changed_time = CURRENT_TIMESTAMP,'
                . ' update_time = CURRENT_TIMESTAMP, updated_by = :by'
                . ' WHERE id = :id AND delete_time IS NULL',
                ['hash' => $hash, 'by' => $currentActor->writerId(), 'id' => $id],
            );
            if ($changed !== 1) {
                throw OrgException::userNotFound();
            }
            $this->versions->bumpUsers([$id], AuthzVersionService::CAUSE_ACCOUNT_CHANGED);
            $policy->recordPassword($id, $hash, $currentHash);
            $this->revokeRecoveryTickets($id);
            $this->revokeSessions($id, 'password_reset');
            $this->audit->record($currentActor, 'user', 'reset-password', '重置了用户' . $nickname . '的密码', 'user', (string) $id, $nickname, $requestId, $ip, $device);
        });
    }

    /** @param list<int> $roleIds */
    public function assignRoles(int $id, array $roleIds, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        if ($roleIds === []) {
            throw OrgException::invalid(['role_ids' => ['请至少选一个角色']]);
        }
        $row = $this->requireAlive($id);
        $this->assertVisible($row, $actor);
        $this->assertRefs(OrgSql::int($row['dept_id'] ?? null), null, $roleIds);
        $flags = $this->flagsForRoles($roleIds);
        $stillEnabled = OrgSql::int($row['status'] ?? 1) === 1;
        $this->guardLastAdmin($id, $stillEnabled && $flags['is_super']);
        $nickname = OrgSql::str($row['nickname'] ?? null);
        $this->connection->transactional(function () use ($id, $roleIds, $actor, $nickname, $requestId, $ip, $device): void {
            $this->lockRoles();
            $this->assertRefs(null, null, $roleIds, true);
            $currentActor = $this->revalidateActor($id, $actor, PermissionRegistry::USER_ASSIGN_ROLE);
            $current = $this->requireAlive($id);
            $this->assertVisible($current, $currentActor);
            $flags = $this->flagsForRoles($roleIds);
            $this->assertGrantableRoles($roleIds, $currentActor);
            $this->assertSudo($this->isTruthy($current['is_super'] ?? null) || $flags['is_super'], $currentActor);
            $stillEnabled = OrgSql::int($current['status'] ?? 1) === 1;
            $this->guardLastAdmin($id, $stillEnabled && $flags['is_super']);
            $scopeBeforeGrant = $this->scopes->resolveForActor($currentActor);
            $this->replaceRoles($id, $roleIds);
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET is_super = :is_super, is_admin = :is_admin,'
                . ' update_time = CURRENT_TIMESTAMP WHERE id = :id',
                [
                    'is_super' => (int) $this->dialect()->booleanValue($flags['is_super']),
                    'is_admin' => (int) $this->dialect()->booleanValue($flags['is_admin']),
                    'id' => $id,
                ],
            );
            $this->assertGrantScope($id, $scopeBeforeGrant);
            $this->restrictMfaSessions($id);
            $this->versions->bumpUsers([$id], AuthzVersionService::CAUSE_USER_ROLES_CHANGED);
            $this->audit->record($currentActor, 'user', 'assign-role', '调整了用户' . $nickname . '的角色', 'user', (string) $id, $nickname, $requestId, $ip, $device);
        });
    }

    /** 角色成员原子加入：事务内重读成员关系，不用列表快照覆盖并发变更。 */
    public function addRole(int $userId, int $roleId, OrgActor $actor, string $requestId, ?string $ip, ?string $device, string $permission): void
    {
        $this->changeRoleMembership($userId, $roleId, true, $actor, $requestId, $ip, $device, $permission);
    }

    /** 角色成员原子移除：事务内重读成员关系，并保留最后超管护栏。 */
    public function removeRole(int $userId, int $roleId, OrgActor $actor, string $requestId, ?string $ip, ?string $device, string $permission): void
    {
        $this->changeRoleMembership($userId, $roleId, false, $actor, $requestId, $ip, $device, $permission);
    }

    private function changeRoleMembership(int $userId, int $roleId, bool $add, OrgActor $actor, string $requestId, ?string $ip, ?string $device, string $permission): void
    {
        if ($userId < 1 || $roleId < 1) {
            throw OrgException::invalid(['user_id' => [\Sandadmin\Application\Error\ErrorText::detail('id_invalid')]]);
        }
        $this->connection->transactional(function () use ($userId, $roleId, $add, $actor, $requestId, $ip, $device, $permission): void {
            $this->lockRoles();
            $this->assertRefs(null, null, [$roleId], true);
            $currentActor = $this->revalidateActor($userId, $actor, $permission);
            $current = $this->requireAlive($userId);
            $this->assertVisible($current, $currentActor);
            $roleIds = [];
            foreach ($this->connection->iterateColumn('SELECT role_id FROM sand_system_user_role WHERE user_id = ? ORDER BY role_id', [$userId]) as $value) {
                if (is_numeric($value)) {
                    $roleIds[] = (int) $value;
                }
            }
            $hasRole = in_array($roleId, $roleIds, true);
            if ($add && $hasRole) {
                return;
            }
            if (!$add && !$hasRole) {
                return;
            }
            if ($add) {
                $this->assertGrantableRoles([$roleId], $currentActor);
                $roleIds[] = $roleId;
            } else {
                $roleIds = array_values(array_filter($roleIds, static fn (int $id): bool => $id !== $roleId));
            }
            $flags = $this->flagsForRoles($roleIds);
            $this->assertSudo($this->isTruthy($current['is_super'] ?? null) || $flags['is_super'], $currentActor);
            $stillEnabled = OrgSql::int($current['status'] ?? 1) === 1;
            $this->guardLastAdmin($userId, $stillEnabled && $flags['is_super']);
            $scopeBeforeGrant = $this->scopes->resolveForActor($currentActor);
            $this->replaceRoles($userId, $roleIds);
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET is_super = :is_super, is_admin = :is_admin, update_time = CURRENT_TIMESTAMP WHERE id = :id',
                [
                    'is_super' => (int) $this->dialect()->booleanValue($flags['is_super']),
                    'is_admin' => (int) $this->dialect()->booleanValue($flags['is_admin']),
                    'id' => $userId,
                ],
            );
            $this->assertGrantScope($userId, $scopeBeforeGrant);
            $this->restrictMfaSessions($userId);
            $this->versions->bumpUsers([$userId], AuthzVersionService::CAUSE_USER_ROLES_CHANGED);
            $nickname = OrgSql::str($current['nickname'] ?? null);
            $this->audit->record(
                $currentActor,
                'role',
                $add ? 'member-add' : 'member-remove',
                ($add ? '把用户' : '把用户') . $nickname . ($add ? '加入角色' : '移出角色'),
                'user',
                (string) $userId,
                $nickname,
                $requestId,
                $ip,
                $device,
            );
        });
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
        $fileId = UserExportFile::write($this->connection, $csv, $by);
        $result = json_encode(['file_id' => $fileId], JSON_UNESCAPED_UNICODE);
        $dialect = $this->dialect();
        // public_id 由库默认值生成；uuid 在 PG 经驱动读出即为文本，与回读列同形
        $params = ['payload' => $payload, 'result' => is_string($result) ? $result : '{}', 'by' => $by];
        $idColumn = '';
        $idValue = '';
        if ($dialect->isMysql()) {
            // MySQL 基线把任务运行主键归为雪花 bigint；PostgreSQL 仍用身份列默认值
            $params['id'] = SnowflakeRuntime::next();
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
    public function options(?string $keyword, ?int $deptId, OrgActor $actor): array
    {
        $scope = $this->scopes->resolveForActor($actor)->buildCondition('u.id', 'u.dept_id', 'option_scope');
        $where = ['u.delete_time IS NULL', $scope->sql];
        $params = $scope->params;
        $types = $scope->types;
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
            $types,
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

    /** @param list<int> $roleIds */
    private function assertRefs(?int $deptId, ?int $postId, array $roleIds, bool $lockRoles = false): void
    {
        if ($deptId !== null) {
            $dept = OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_dept WHERE id = ?', [$deptId]));
            if ($dept !== 1) {
                throw OrgException::deptNotFound();
            }
        }
        if ($postId !== null) {
            $post = OrgSql::int($this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_post WHERE id = ?', [$postId]));
            if ($post !== 1) {
                throw OrgException::postNotFound();
            }
        }
        if ($roleIds === []) {
            return;
        }
        if ($lockRoles) {
            $foundRows = $this->connection->fetchFirstColumn(
                'SELECT id FROM sand_system_role WHERE id IN (:role_ids) ORDER BY id' . $this->forUpdate(),
                ['role_ids' => array_values(array_unique($roleIds))],
                ['role_ids' => ArrayParameterType::INTEGER],
            );
            $found = count($foundRows);
        } else {
            $found = OrgSql::int($this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_role WHERE id IN (:role_ids)',
                ['role_ids' => $roleIds],
                ['role_ids' => ArrayParameterType::INTEGER],
            ));
        }
        if ($found !== count(array_unique($roleIds))) {
            throw OrgException::roleNotFound();
        }
    }

    /** 角色权限与用户授权读写共用同一串行点，防止授权检查后角色权限被并发收窄。 */
    private function lockRoles(): void
    {
        $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_role ORDER BY id' . $this->forUpdate(),
        );
    }

    /** 写事务内按用户编号固定顺序锁定操作人与目标，权限版本递增会争抢同一行从而形成串行点。 */
    private function lockUsers(int $targetId, int $actorId): void
    {
        $ids = array_values(array_unique(array_filter([$targetId, $actorId], static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return;
        }
        sort($ids);
        $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_user WHERE id IN (:ids) ORDER BY id' . $this->forUpdate(),
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }

    private function forUpdate(): string
    {
        return stripos($this->connection->getDriver()::class, 'sqlite') === false ? ' FOR UPDATE' : '';
    }

    /** 重新读取操作人本人、角色与权限码；调用前必须先锁住本人用户行。 */
    private function reloadActor(OrgActor $actor): OrgActor
    {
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

        return new OrgActor(
            $actor->userId,
            OrgSql::str($row['nickname'] ?? null),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            $isSuper,
            $isSuper ? ['*'] : $this->permissionCodes($actor->userId),
            $hasSudo,
            $actor->sessionId,
        );
    }

    /** 写事务内的最终授权：操作人仍启用、仍持入口权限码，再返回刷新后的 actor。 */
    private function revalidateActor(int $targetId, OrgActor $actor, string $permission): OrgActor
    {
        $this->lockUsers($targetId, $actor->userId);
        $current = $this->reloadActor($actor);
        if (!$current->can($permission)) {
            throw OrgException::denied();
        }

        return $current;
    }

    /** 角色赋予管理权限或强制 MFA 后，未绑定账号的旧会话立刻降为受限范围。 */
    private function restrictMfaSessions(int $userId): void
    {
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
            ['user_id' => $userId, 'admin_codes' => self::ADMIN_CODES],
            ['admin_codes' => ArrayParameterType::STRING],
        );
        if (!is_array($row)) {
            return;
        }
        $required = $this->isTruthy($row['is_super'] ?? null)
            || $this->isTruthy($row['effective_admin'] ?? null)
            || $this->isTruthy($row['role_requires_mfa'] ?? null);
        if ($required && !$this->isTruthy($row['has_mfa'] ?? null)) {
            $this->connection->executeStatement(
                "UPDATE sand_system_session SET access_scope = 'mfa_enroll'"
                . ' WHERE user_id = :user_id AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                ['user_id' => $userId],
            );
        }
    }

    private function isTruthy(mixed $value): bool
    {
        return $value === true || $value === 't' || OrgSql::int($value) === 1;
    }

    /** 机器凭证没有 sudo 会话；凡涉及超管归属或超管本身的写都必须持有效 sudo 窗口。 */
    private function assertSudo(bool $required, OrgActor $actor): void
    {
        if ($required && !$actor->hasSudo) {
            throw OrgException::sudoRequired();
        }
    }

    /** @param list<int> $roleIds 角色授出的权限集不得超过操作人当前权限集；超级角色也只有当前超管能授予。 */
    private function assertGrantableRoles(array $roleIds, OrgActor $actor): void
    {
        $roleIds = array_values(array_unique(array_filter($roleIds, static fn (int $id): bool => $id > 0)));
        if ($roleIds === []) {
            return;
        }
        $super = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE is_super AND id IN (:role_ids)',
            ['role_ids' => $roleIds],
            ['role_ids' => ArrayParameterType::INTEGER],
        ));
        if ($super > 0 && !$actor->isSuper) {
            throw OrgException::denied();
        }
        if ($actor->isSuper) {
            return;
        }
        $held = array_fill_keys($actor->permissions, true);
        foreach ($this->connection->iterateColumn(
            'SELECT DISTINCT permission_code FROM sand_system_role_permission WHERE role_id IN (:role_ids)',
            ['role_ids' => $roleIds],
            ['role_ids' => ArrayParameterType::INTEGER],
        ) as $code) {
            if (is_string($code) && !isset($held[$code])) {
                throw OrgException::denied();
            }
        }
    }

    /**
     * 授权后的目标有效数据范围必须被操作人自己的有效范围覆盖。
     * 该检查用角色替换前已重验的操作人范围，对照角色替换后同事务内的目标范围；自授与代授扩权都拒绝。
     */
    private function assertGrantScope(int $targetUserId, DataScopeConstraint $actorScope): void
    {
        $target = $this->requireAlive($targetUserId);
        $targetActor = new OrgActor(
            $targetUserId,
            OrgSql::str($target['nickname'] ?? null),
            ($target['dept_id'] ?? null) === null ? null : OrgSql::int($target['dept_id']),
            $this->isTruthy($target['is_super'] ?? null),
            [],
        );
        $targetScope = $this->scopes->resolveForActor($targetActor);
        if ($targetScope->unrestricted) {
            if (!$actorScope->unrestricted) {
                throw OrgException::denied();
            }

            return;
        }
        $targetDeptId = ($target['dept_id'] ?? null) === null ? null : OrgSql::int($target['dept_id']);
        if ($targetScope->selfUserId !== null && !$actorScope->allowsUser($targetUserId, $targetDeptId)) {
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
        $super = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role WHERE is_super AND id IN (:role_ids)',
            ['role_ids' => $roleIds],
            ['role_ids' => ArrayParameterType::INTEGER],
        ));
        $admin = OrgSql::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_role_permission WHERE role_id IN (:role_ids)'
            . ' AND permission_code IN (:permission_codes)',
            ['role_ids' => $roleIds, 'permission_codes' => self::ADMIN_CODES],
            ['role_ids' => ArrayParameterType::INTEGER, 'permission_codes' => ArrayParameterType::STRING],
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
            throw OrgException::invalid(['password' => [ErrorText::detail('password_required')]]);
        }
        $passwordHash = $this->hashPassword($password);
        // 布尔按 (int) booleanValue 绑参：execute 数组恒字符串绑定，'0'/'1' 两库布尔列都合法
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
                'password_hash' => $passwordHash,
                'is_super' => (int) $this->dialect()->booleanValue($isSuper),
                'is_admin' => (int) $this->dialect()->booleanValue($isAdmin),
                'status' => $draft['status'],
                'by' => $by > 0 ? $by : null,
            ],
            'sand_system_user',
            ['id'],
        );

        $userId = OrgSql::int($inserted['id'] ?? null);
        (new PasswordPolicyService($this->connection))->recordPassword($userId, $passwordHash);
        (new OrgMembershipStore($this->connection))->addDefaultMember($userId);

        return $userId;
    }

    /** @param list<int> $roleIds */
    private function replaceRoles(int $userId, array $roleIds): void
    {
        $this->connection->executeStatement('DELETE FROM sand_system_user_role WHERE user_id = ?', [$userId]);
        foreach (array_unique($roleIds) as $roleId) {
            $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        }
    }

    private function revokeRecoveryTickets(int $userId): void
    {
        $ticketIds = $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_recovery_ticket WHERE user_id = :id AND used_time IS NULL AND revoked_time IS NULL',
            ['id' => $userId],
        );
        $this->connection->executeStatement(
            'UPDATE sand_system_recovery_ticket SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'replaced\''
            . ' WHERE user_id = :id AND used_time IS NULL AND revoked_time IS NULL',
            ['id' => $userId],
        );
        $ids = [];
        foreach ($ticketIds as $ticketId) {
            $value = OrgSql::int($ticketId);
            if ($value > 0) {
                $ids[] = $value;
            }
        }
        if ($ids !== []) {
            $this->connection->executeStatement(
                'UPDATE sand_system_recovery_outbox SET state = \'cancelled\', update_time = CURRENT_TIMESTAMP'
                . ' WHERE ticket_id IN (' . implode(',', $ids) . ') AND state IN (\'pending\', \'sending\')',
            );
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

    /** 当前会话滑动续期：同事务先吊销旧令牌再签发新令牌，避免两个有效令牌并存。 */
    public function rotateSession(int $userId, string $oldToken, string $newToken, ?string $ip, ?string $device): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $oldToken) !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $newToken) !== 1) {
            throw OrgException::unauthenticated();
        }
        $this->connection->transactional(function () use ($userId, $oldToken, $newToken, $ip, $device): void {
            $updated = $this->connection->executeStatement(
                "UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = 'logout'"
                . ' WHERE user_id = :user AND token_hash = :hash AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                ['user' => $userId, 'hash' => hash('sha256', $oldToken)],
            );
            if ($updated !== 1) {
                throw OrgException::unauthenticated();
            }
            $this->issueSession($userId, $newToken, $ip, $device);
        });
    }

    /** 签发 12 小时绝对有效的新会话；ip 取不出合法值时写 0.0.0.0，会话表里不留空。 */
    public function issueSession(int $userId, string $token, ?string $ip, ?string $device): void
    {
        $address = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
        $dialect = $this->dialect();
        $params = [
            'user' => $userId,
            'hash' => hash('sha256', $token),
            'ip' => $address,
            'device' => $device === null ? '' : mb_substr($device, 0, 64),
            'access_scope' => $this->sessionAccessScope($userId),
        ];
        $idColumn = '';
        $idValue = '';
        if ($dialect->isMysql()) {
            // MySQL 基线把会话主键归为雪花 bigint；PostgreSQL 仍用身份列默认值
            $params['id'] = SnowflakeRuntime::next();
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        $version = OrgSql::int($this->connection->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = ? AND delete_time IS NULL',
            [$userId],
        ));
        if ($version <= 0) {
            throw new \RuntimeException(ErrorText::detail('session_version_missing'));
        }
        $params['credential_version'] = $version;
        $this->connection->executeStatement(
            'INSERT INTO sand_system_session (' . $idColumn . 'user_id, token_hash, auth_method, ip, device_label, access_scope, expire_time, credential_version)'
            . ' VALUES (' . $idValue . ':user, :hash, \'password\', :ip, :device, :access_scope, CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(SessionPolicy::absoluteSeconds(), 'second') . ', :credential_version)',
            $params,
        );
    }

    /** @param array<string, mixed> $row */
    private function assertVisible(array $row, OrgActor $actor): void
    {
        $constraint = $this->scopes->resolveForActor($actor);
        $userId = OrgSql::int($row['id'] ?? null);
        $deptId = ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']);
        if (!$constraint->allowsUser($userId, $deptId)) {
            throw OrgException::denied();
        }
    }

    private function assertDeptVisible(int $deptId, OrgActor $actor): void
    {
        if (!$this->scopes->resolveForActor($actor)->allowsDept($deptId)) {
            throw OrgException::denied();
        }
    }

    /** 强制绑定账号未完成 MFA 时，新签会话只给 mfa_enroll 受限范围。 */
    private function sessionAccessScope(int $userId): string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.is_super,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role aur'
            . ' JOIN sand_system_role ar ON ar.id = aur.role_id AND ar.status = 1'
            . ' JOIN sand_system_role_permission arp ON arp.role_id = ar.id'
            . ' WHERE aur.user_id = u.id AND arp.permission_code IN (:admin_codes)'
            . ' ) AS effective_admin,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = u.id AND r.status = 1 AND r.must_enroll_mfa'
            . ' ) AS role_requires_mfa,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_mfa_credential c'
            . ' WHERE c.user_id = u.id AND c.confirmed_time IS NOT NULL'
            . ' ) AS has_mfa'
            . ' FROM sand_system_user u WHERE u.id = :id AND u.delete_time IS NULL',
            ['id' => $userId, 'admin_codes' => self::ADMIN_CODES],
            ['admin_codes' => ArrayParameterType::STRING],
        );
        if ($row === false) {
            return 'general';
        }
        $required = $this->truthy($row['is_super'] ?? null)
            || $this->truthy($row['effective_admin'] ?? null)
            || $this->truthy($row['role_requires_mfa'] ?? null);

        return $required && !$this->truthy($row['has_mfa'] ?? null) ? 'mfa_enroll' : 'general';
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function guardLastAdmin(int $userId, bool $remainsActiveSuper): void
    {
        if ($remainsActiveSuper) {
            return;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT is_super, status FROM sand_system_user WHERE id = ? AND delete_time IS NULL',
            [$userId],
        );
        if ($row === false) {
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
            . ' WHERE ur.user_id IN (:user_ids) ORDER BY r.id',
            ['user_ids' => $ids],
            ['user_ids' => ArrayParameterType::INTEGER],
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

    /** @return list<int> */
    private function deptAndChildren(int $deptId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'WITH RECURSIVE tree AS ('
            . ' SELECT id FROM sand_system_dept WHERE id = :id'
            . ' UNION SELECT d.id FROM sand_system_dept d JOIN tree t ON d.parent_id = t.id'
            . ') SELECT id FROM tree',
            ['id' => $deptId],
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = OrgSql::int($row);
        }
        if ($ids === []) {
            throw OrgException::deptNotFound();
        }

        return $ids;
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

        return (bool) config('security.forbid_weak', true);
    }

    private function page(mixed $raw): int
    {
        $page = is_numeric($raw) ? (int) $raw : 1;
        if ($page < 1) {
            throw OrgException::invalid(['page' => ['页码不正确']]);
        }

        return $page;
    }

    private function pageSize(mixed $raw): int
    {
        $size = is_numeric($raw) ? (int) $raw : 20;
        if ($size < 1 || $size > 100) {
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
        throw OrgException::invalid(['status' => [ErrorText::detail('status_invalid')]]);
    }

    private function queryId(mixed $raw, string $key): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
            $id = (int) $raw;

            return $id > 0 ? $id : null;
        }
        throw OrgException::invalid([$key => [\Sandadmin\Application\Error\ErrorText::detail('id_invalid')]]);
    }
}
