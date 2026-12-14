<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\PasswordPolicyService;

/**
 * 数据库会话认证器。只按令牌摘要现查会话与账号状态；返回签发时持久化的
 * credential_version 与数据库会话编号，前者交给权限版本校验，后者绑定 sudo 窗口。
 */
final readonly class DatabaseSessionAuthenticator implements Authenticator
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $token = trim($token);
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            throw new UnauthenticatedException();
        }
        $row = $this->connection->fetchAssociative(
            'SELECT s.id AS session_id, s.credential_version, s.revoked_time,'
            . ' u.id AS user_id, u.status, u.delete_time,'
            . ' (u.is_super OR u.is_admin OR EXISTS ('
            . 'SELECT 1 FROM sand_system_user_role ur JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = u.id AND r.is_super = true)) AS privileged'
            . ' FROM sand_system_session s JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash',
            ['hash' => hash('sha256', $token)],
        );
        if ($row === false) {
            throw new UnauthenticatedException();
        }
        $sessionId = OrgSql::int($row['session_id'] ?? null);
        $userId = OrgSql::int($row['user_id'] ?? null);
        $version = OrgSql::int($row['credential_version'] ?? null);
        $valid = ($row['revoked_time'] ?? null) === null
            && OrgSql::int($row['status'] ?? 2) === 1
            && ($row['delete_time'] ?? null) === null
            && $sessionId > 0
            && $userId > 0
            && $version > 0;
        if ($valid) {
            $idleSeconds = $this->truthy($row['privileged'] ?? null)
                ? SessionPolicy::ADMIN_IDLE_SECONDS
                : SessionPolicy::normalIdleSeconds();
            $fresh = $this->connection->fetchOne(
                'SELECT 1 FROM sand_system_session WHERE id = :id AND expire_time > CURRENT_TIMESTAMP'
                . ' AND last_active_time + ' . SqlDialect::fromConnection($this->connection)->intervalExpression($idleSeconds, 'second') . ' > CURRENT_TIMESTAMP',
                ['id' => $sessionId],
            );
            $valid = $fresh !== false && $fresh !== null;
        }
        if (!$valid) {
            throw new SessionExpiredException('会话过期或已吊销');
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP WHERE id = ?',
            [$sessionId],
        );
        (new PasswordPolicyService($this->connection))->refreshExpiration($userId);

        return new AuthenticatedUser((string) $userId, $version, $sessionId);
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
