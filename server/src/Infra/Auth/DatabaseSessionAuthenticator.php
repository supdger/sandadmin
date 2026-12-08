<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\PasswordPolicyService;

/**
 * 数据库会话认证器。只按令牌摘要查库，不保存令牌或请求状态；
 * 每次认证现查吊销/过期/账号状态，并顺带同步密码过期强制改密标记。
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
            throw new UnauthenticatedException('请先登录');
        }
        $row = $this->connection->fetchAssociative(
            'SELECT s.id AS session_id, s.expire_time, s.revoked_time, u.id AS user_id, u.authz_version, u.status, u.delete_time'
            . ' FROM sand_system_session s JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash',
            ['hash' => hash('sha256', $token)],
        );
        if ($row === false) {
            throw new UnauthenticatedException('请先登录');
        }
        $valid = ($row['revoked_time'] ?? null) === null
            && OrgSql::int($row['status'] ?? 2) === 1
            && ($row['delete_time'] ?? null) === null;
        if ($valid) {
            $fresh = $this->connection->fetchOne(
                'SELECT 1 FROM sand_system_session WHERE id = :id AND expire_time > CURRENT_TIMESTAMP',
                ['id' => OrgSql::int($row['session_id'] ?? null)],
            );
            $valid = $fresh !== false && $fresh !== null;
        }
        if (!$valid) {
            throw new SessionExpiredException('会话过期或已吊销');
        }
        $sessionId = OrgSql::int($row['session_id'] ?? null);
        $userId = OrgSql::int($row['user_id'] ?? null);
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP WHERE id = ?',
            [$sessionId],
        );
        (new PasswordPolicyService($this->connection))->refreshExpiration($userId);

        return new AuthenticatedUser((string) $userId, max(1, OrgSql::int($row['authz_version'] ?? 1)), $sessionId);
    }
}
