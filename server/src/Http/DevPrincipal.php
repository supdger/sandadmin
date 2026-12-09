<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use app\support\DevLoginGate;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\IamTokenBoundary;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

/**
 * 开发本机登录之后的操作人。
 * 只在 SAND_DEV_LOGIN、回环地址、没有转发头、并且请求带了可核验的平台后台会话令牌时生效。
 * SandIAM 产品用户令牌即使格式合法，也绝不进入平台后台身份链。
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
        if (!DevLoginGate::allowed($request)) {
            return null;
        }
        $header = $request->header('authorization');
        if (!is_string($header) || !str_starts_with(strtolower($header), 'bearer ')) {
            return null;
        }
        $token = trim(substr($header, 7));
        if ($token === '' || IamTokenBoundary::isSandIamCredential($token)) {
            return null;
        }
        $row = $this->sessionUser($token);
        if ($row === null) {
            return null;
        }

        return new OrgActor(
            OrgSql::int($row['id'] ?? null),
            OrgSql::str($row['nickname'] ?? '开发账号'),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            true,
            ['*'],
        );
    }

    /**
     * 开发本机登录签发一枚真实落库的平台后台会话；返回的明文只出现这一次。
     *
     * @return array{token:string,user:array<string,mixed>}
     */
    public function issue(string $ip, ?string $device): array
    {
        $row = $this->ensure();
        if ($row === null) {
            throw new \RuntimeException('开发账号不可用');
        }
        $token = bin2hex(random_bytes(32));
        $this->register($token, $ip, $device);

        return ['token' => $token, 'user' => $row];
    }

    /**
     * 把开发登录链已经生成的令牌登记成可核验的平台后台会话。
     *
     * @return array<string,mixed>
     */
    public function register(string $token, string $ip, ?string $device): array
    {
        $row = $this->ensure();
        if ($row === null) {
            throw new \RuntimeException('开发账号不可用');
        }
        $dialect = $this->resolveDialect();
        $params = [
            'user' => OrgSql::int($row['id']),
            'hash' => hash('sha256', $token),
            'ip' => filter_var($ip, FILTER_VALIDATE_IP) === false ? '127.0.0.1' : $ip,
            'device' => $device === null ? '' : mb_substr($device, 0, 64),
        ];
        $idColumn = '';
        $idValue = '';
        if ($dialect->isMysql()) {
            $params['id'] = \Sandadmin\Infra\Id\SnowflakeRuntime::next();
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_session (' . $idColumn . 'user_id, token_hash, auth_method, ip, device_label, expire_time)'
            . ' VALUES (' . $idValue . ':user, :hash, \'dev\', :ip, :device, CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(1, 'day') . ')',
            $params,
        );

        return $row;
    }

    /** @return array<string,mixed>|null */
    private function sessionUser(string $token): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, u.nickname, u.dept_id FROM sand_system_session s'
            . ' JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND u.status = 1 AND u.delete_time IS NULL',
            ['hash' => hash('sha256', $token)],
        );

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    private function ensure(): ?array
    {
        $found = $this->connection->fetchAssociative(
            'SELECT id, nickname, dept_id, status FROM sand_system_user WHERE lower(username) = \'admin\' AND delete_time IS NULL',
        );
        if ($found !== false) {
            return OrgSql::int($found['status'] ?? null) === 1 ? $found : null;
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

        return $userId;
    }

    private function resolveDialect(): SqlDialect
    {
        return SqlDialect::fromConnection($this->connection);
    }
}
