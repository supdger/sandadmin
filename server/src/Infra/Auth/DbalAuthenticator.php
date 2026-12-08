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

/**
 * sand_system_session 的真实认证入口：只按令牌 SHA-256 查库，
 * 吊销、过期、停用或软删账号一律按会话失效拒绝；用户号与权限版本
 * 每次请求都从主库当前行读出，不用进程内缓存冒充可信主体。
 */
final readonly class DbalAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $hash = hash('sha256', $token);
        $row = $this->connection->fetchAssociative(
            'SELECT u.id AS user_id, u.authz_version, u.status, u.delete_time'
            . ' FROM sand_system_session s'
            . ' JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP',
            ['hash' => $hash],
        );
        if (!is_array($row)) {
            if ($this->sessionExists($hash)) {
                throw new SessionExpiredException();
            }
            throw new UnauthenticatedException();
        }

        $status = is_numeric($row['status'] ?? null) ? (int) $row['status'] : 2;
        if ($status !== 1 || ($row['delete_time'] ?? null) !== null) {
            throw new SessionExpiredException();
        }
        $userId = $row['user_id'] ?? null;
        $version = $row['authz_version'] ?? null;
        if (!is_numeric($userId) || !is_numeric($version)) {
            throw new UnauthenticatedException();
        }

        return new AuthenticatedUser((string) (int) $userId, (int) $version);
    }

    private function sessionExists(string $hash): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_session WHERE token_hash = :hash',
            ['hash' => $hash],
        );

        return $found !== false && $found !== null;
    }
}
