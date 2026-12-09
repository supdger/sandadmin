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

/** 机器令牌版本认证：返回令牌签发时持久化的 credential_version，是否过期由外层版本校验收口。 */
final readonly class ApiTokenAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $row = $this->connection->fetchAssociative(
            'SELECT t.user_id, t.credential_version, t.revoked_time, u.status, u.delete_time'
            . ' FROM sand_system_api_token t'
            . ' JOIN sand_system_user u ON u.id = t.user_id'
            . ' WHERE t.token_hash = :hash AND t.expire_time > CURRENT_TIMESTAMP',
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
