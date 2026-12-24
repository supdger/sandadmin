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

/** sand_system_session 数据库会话校验；只存令牌摘要，成功时刷新活跃时间。 */
final readonly class SessionAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            throw new UnauthenticatedException();
        }
        $hash = hash('sha256', $token);
        $exists = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_session WHERE token_hash = :token_hash LIMIT 1',
            ['token_hash' => $hash],
        );
        if ($exists === false || $exists === null) {
            throw new UnauthenticatedException();
        }

        $dialect = SqlDialect::fromConnection($this->connection);
        $adminIdle = $dialect->intervalExpression(SessionPolicy::adminIdleSeconds(), 'second');
        $normalIdle = $dialect->intervalExpression(SessionPolicy::normalIdleSeconds(), 'second');
        $absoluteLife = $dialect->intervalExpression(SessionPolicy::absoluteSeconds(), 'second');
        $row = $this->connection->fetchAssociative(
            'SELECT s.id AS session_id, u.id AS user_id, u.authz_version'
            . ' FROM sand_system_session s'
            . ' INNER JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :token_hash'
            . ' AND s.revoked_time IS NULL'
            . ' AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND s.create_time > CURRENT_TIMESTAMP - ' . $absoluteLife
            . ' AND ('
            . ' ((u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $adminIdle . ')'
            . ' OR (NOT (u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $normalIdle . ')'
            . ' )'
            . ' AND u.status = 1'
            . ' AND u.delete_time IS NULL'
            . ' LIMIT 1',
            ['token_hash' => $hash],
        );
        if (!is_array($row)) {
            throw new SessionExpiredException();
        }
        $userId = self::positiveInt($row['user_id'] ?? null);
        $authzVersion = self::positiveInt($row['authz_version'] ?? null);
        $sessionId = self::positiveInt($row['session_id'] ?? null);
        if ($userId === null || $authzVersion === null || $sessionId === null) {
            throw new UnauthenticatedException();
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND revoked_time IS NULL',
            ['id' => $sessionId],
        );

        return new AuthenticatedUser((string) $userId, $authzVersion, (string) $sessionId);
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return null;
        }
        $number = (int) $value;

        return $number > 0 ? $number : null;
    }
}
