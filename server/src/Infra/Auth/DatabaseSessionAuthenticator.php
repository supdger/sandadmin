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

/**
 * 数据库会话认证器。只按令牌摘要现查会话与账号状态；
 * 返回的数据库会话编号是 sudo 窗口唯一可信绑定对象。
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
            'SELECT s.id AS session_id, u.id AS user_id, u.authz_version'
            . ' FROM sand_system_session s JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND u.status = 1 AND u.delete_time IS NULL',
            ['hash' => hash('sha256', $token)],
        );
        if ($row === false) {
            throw new SessionExpiredException('会话过期或已吊销');
        }
        $sessionId = OrgSql::int($row['session_id'] ?? null);
        $userId = OrgSql::int($row['user_id'] ?? null);
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP WHERE id = ?',
            [$sessionId],
        );

        return new AuthenticatedUser((string) $userId, max(1, OrgSql::int($row['authz_version'] ?? 1)), $sessionId);
    }
}
