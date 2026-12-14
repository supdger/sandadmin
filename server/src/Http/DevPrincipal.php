<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\DevTokenAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Tenancy\DbalOrgMembershipStore;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

/**
 * 开发本机登录之后的操作人。
 * 开发令牌只在 SAND_DEV_LOGIN、回环地址、没有转发头时生效；
 * 未走开发令牌时仍回落到真实会话身份，不能让开发构建丢掉浏览器登录链。
 * 令牌必须与开发登录端点落库的 api_token 记录逐字对应；验票通过后
 * 返回该令牌绑定账号，不用 Bearer 的存在本身另造管理员。
 */
final class DevPrincipal implements PrincipalProvider
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function resolve(object $request): ?OrgActor
    {
        if (!$request instanceof Request) {
            return null;
        }
        $header = $request->header('authorization');
        $token = is_string($header) && str_starts_with(strtolower($header), 'bearer ')
            ? trim(substr($header, 7))
            : '';
        $sessionActor = SessionPrincipal::fromConnection($this->connection)->resolve($request);
        if ($sessionActor !== null) {
            // 已认证浏览器会话优先，混带 Bearer 不能把人替换成开发管理员。
            return $sessionActor;
        }
        $row = (new DevTokenAuthenticator($this->connection))->verifiedRow($request, $token);
        if ($row !== null) {
            $userId = OrgSql::int($row['id'] ?? null);
            $isSuper = ($row['is_super'] ?? null) === true || ($row['is_super'] ?? null) === 1 || ($row['is_super'] ?? null) === '1' || ($row['is_super'] ?? null) === 't';
            return new OrgActor(
                $userId,
                OrgSql::str($row['nickname'] ?? '开发账号'),
                ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
                $isSuper,
                $this->permissionsFor($userId, $isSuper),
            );
        }

        return null;
    }


    /** @return list<string> */
    private function permissionsFor(int $userId, bool $isSuper): array
    {
        if ($isSuper) {
            return ['*'];
        }
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT rp.permission_code FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' JOIN sand_system_role_permission rp ON rp.role_id = r.id'
            . ' WHERE ur.user_id = ? ORDER BY rp.permission_code',
            [$userId],
        );
        $permissions = [];
        foreach ($rows as $row) {
            if (is_string($row) && $row !== '') {
                $permissions[] = $row;
            }
        }

        return $permissions;
    }

    /**
     * 开发登录签发端共用同一套账号准备逻辑。
     *
     * @return array<string, mixed>|null
     */
    public function ensureDevUser(): ?array
    {
        return $this->ensure();
    }

    /** @return array<string, mixed>|null */
    private function ensure(): ?array
    {
        $found = $this->connection->fetchAssociative(
            'SELECT id, nickname, dept_id FROM sand_system_user WHERE lower(username) = \'admin\' AND delete_time IS NULL',
        );
        if ($found !== false) {
            return $found;
        }
        $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID);
        $created = $this->connection->transactional(function () use ($hash): array {
            $deptId = $this->ensureDeptId();
            $roleId = OrgSql::int($this->connection->fetchOne(
                'SELECT id FROM sand_system_role WHERE is_super LIMIT 1',
            ));
            if ($roleId <= 0) {
                $roleId = $this->createSuperRole();
            }
            $userId = $this->createAdminUser($deptId, $hash);
            $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
            $loaded = $this->connection->fetchAssociative(
                'SELECT id, nickname, dept_id FROM sand_system_user WHERE id = ?',
                [$userId],
            );

            return $loaded === false ? [] : $loaded;
        });

        return $created === [] ? null : $created;
    }

    private function ensureDeptId(): int
    {
        $existing = OrgSql::int($this->connection->fetchOne(
            'SELECT id FROM sand_system_dept WHERE parent_id IS NULL AND name = \'开发部门\'',
        ));
        if ($existing > 0) {
            return $existing;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_dept (name, status) VALUES (\'开发部门\', 1) '
            . $this->resolveDialect()->upsertNothingClause(['parent_id', 'name']),
        );
        $created = OrgSql::int($this->connection->fetchOne(
            'SELECT id FROM sand_system_dept WHERE parent_id IS NULL AND name = \'开发部门\'',
        ));
        if ($created <= 0) {
            throw new \RuntimeException('开发部门创建后未取到编号');
        }

        return $created;
    }

    private function createSuperRole(): int
    {
        $row = $this->resolveDialect()->insertAndReturn(
            $this->connection,
            'INSERT INTO sand_system_role (name, code, is_system, is_super, data_scope)'
            . ' VALUES (\'超级管理员\', \'super\', true, true, \'all\')',
            [],
            'sand_system_role',
            ['id'],
        );
        $roleId = OrgSql::int($row['id'] ?? null);
        if ($roleId <= 0) {
            throw new \RuntimeException('开发角色创建后未取到编号');
        }

        return $roleId;
    }

    private function createAdminUser(int $deptId, string $hash): int
    {
        $row = $this->resolveDialect()->insertAndReturn(
            $this->connection,
            'INSERT INTO sand_system_user (username, phone, nickname, dept_id, password_hash, password_policy_tier,'
            . ' is_super, is_admin, status) VALUES (\'admin\', \'13900001111\', \'开发账号\', :dept, :hash, \'admin\', true, true, 1)',
            ['dept' => $deptId, 'hash' => $hash],
            'sand_system_user',
            ['id'],
        );
        $userId = OrgSql::int($row['id'] ?? null);
        if ($userId <= 0) {
            throw new \RuntimeException('开发账号创建后未取到编号');
        }
        (new DbalOrgMembershipStore($this->connection))->addDefaultMember($userId);

        return $userId;
    }

    private function resolveDialect(): SqlDialect
    {
        return SqlDialect::fromConnection($this->connection);
    }
}
