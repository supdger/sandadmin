<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;

/**
 * sand_system_session 的生产认证实现：只按令牌 SHA-256 摘要查库，
 * 有效会话必须未吊销、未过期，且用户启用未软删。
 */
final readonly class PdoAuthenticator implements Authenticator
{
    public function __construct(private \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        $token = trim($token);
        if ($token === '') {
            throw new UnauthenticatedException();
        }
        $hash = hash('sha256', $token);
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.authz_version'
            . ' FROM sand_system_session s'
            . ' JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :hash AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND u.status = 1 AND u.delete_time IS NULL'
        );
        $statement->execute(['hash' => $hash]);
        $row = $statement->fetch();
        if (is_array($row) && is_numeric($row['id'] ?? null) && is_numeric($row['authz_version'] ?? null)) {
            return new AuthenticatedUser((string) (int) $row['id'], (int) $row['authz_version']);
        }

        $knownStatement = $this->pdo->prepare('SELECT 1 FROM sand_system_session WHERE token_hash = :hash LIMIT 1');
        $knownStatement->execute(['hash' => $hash]);
        $known = $knownStatement->fetchColumn();
        if (is_numeric($known)) {
            throw new SessionExpiredException();
        }

        throw new UnauthenticatedException();
    }
}
