<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use app\support\DevLoginGate;
use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use support\Request;

/**
 * 开发登录 Bearer 的统一验票口：签发端写入 sand_system_api_token，
 * 认证中间件与业务主体解析都只能用这里核对同一行记录、同一 scope 与同一有效期。
 */
final readonly class DevTokenAuthenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(Request $request, string $token): AuthenticatedUser
    {
        $row = $this->verifiedRow($request, $token);
        if ($row === null) {
            throw new UnauthenticatedException();
        }
        if (($row['revoked_time'] ?? null) !== null) {
            throw new SessionExpiredException();
        }
        $userId = $row['id'] ?? null;
        $version = $row['authz_version'] ?? null;
        if (!is_numeric($userId) || !is_numeric($version)) {
            throw new UnauthenticatedException();
        }

        return new AuthenticatedUser((string) (int) $userId, max(1, (int) $version));
    }

    /** @return array<string, mixed>|null */
    public function verifiedRow(Request $request, string $token): ?array
    {
        if (!DevLoginGate::allowed($request) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, u.nickname, u.dept_id, u.authz_version, t.credential_version, t.revoked_time, t.scopes,'
            . ' (u.is_super OR EXISTS (SELECT 1 FROM sand_system_user_role ur JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1 AND r.is_super WHERE ur.user_id = u.id)) AS is_super'
            . ' FROM sand_system_api_token t'
            . ' JOIN sand_system_user u ON u.id = t.user_id AND u.status = 1 AND u.delete_time IS NULL'
            . ' WHERE t.token_hash = :hash AND t.expire_time > CURRENT_TIMESTAMP',
            ['hash' => hash('sha256', $token)],
        );
        if (!is_array($row) || !is_string($row['scopes'] ?? null)
            || !is_numeric($row['authz_version'] ?? null) || !is_numeric($row['credential_version'] ?? null)
            || (int) $row['authz_version'] !== (int) $row['credential_version']) {
            return null;
        }
        try {
            $scopes = json_decode($row['scopes'], true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($scopes) || $scopes !== ['DEV-LOGIN']) {
            return null;
        }

        return $row;
    }
}
