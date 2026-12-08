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
 * 返回该行签发时持久化的独立 credential_version；用户当前权威版本
 * 是否仍等于它由外层 VersionedAuthenticator 判定。
 */
final readonly class DbalSessionAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $row = $this->connection->fetchAssociative(
            'SELECT s.user_id, s.credential_version, s.revoked_time, u.status, u.delete_time'
            . ' FROM sand_system_session s'
            . ' JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash AND s.expire_time > CURRENT_TIMESTAMP',
            ['hash' => hash('sha256', $token)],
        );
        if (!is_array($row)) {
            throw new UnauthenticatedException();
        }
        if (($row['revoked_time'] ?? null) !== null) {
            throw new SessionExpiredException();
        }
        $status = is_numeric($row['status'] ?? null) ? (int) $row['status'] : 2;
        if ($status !== 1 || ($row['delete_time'] ?? null) !== null) {
            throw new SessionExpiredException();
        }
        $userId = $row['user_id'] ?? null;
        $version = $row['credential_version'] ?? null;
        if (!is_numeric($userId) || !is_numeric($version)) {
            throw new UnauthenticatedException();
        }

        return new AuthenticatedUser((string) (int) $userId, (int) $version);
    }

}
