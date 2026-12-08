<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Mcp;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthzVersionValidator;
use Sandadmin\Domain\Auth\VersionedAuthenticator;
use Sandadmin\Domain\Mcp\CredentialVerifier;
use Sandadmin\Domain\Mcp\McpIdentity;
use Sandadmin\Infra\Auth\ApiTokenAuthenticator;
use Sandadmin\Infra\Auth\DbalAuthzReader;
use Sandadmin\Infra\Auth\DirectAuthzTrigger;

/**
 * 正式机器令牌校验：先经 VersionedAuthenticator 比对独立凭证版本，
 * 再读取同一令牌行的 scope 与权限码；库不可用、数据畸形或版本倒退都 fail closed。
 */
final readonly class DbalTokenVerifier implements CredentialVerifier
{
    private function __construct(
        private VersionedAuthenticator $authenticator,
        private Connection $connection,
    ) {
    }

    public static function fromConnection(Connection $connection): self
    {
        $validator = new AuthzVersionValidator(new DbalAuthzReader($connection), new DirectAuthzTrigger());

        return new self(new VersionedAuthenticator(new ApiTokenAuthenticator($connection), $validator), $connection);
    }

    public function verify(string $token): ?McpIdentity
    {
        if ($token === '') {
            return null;
        }
        try {
            $user = $this->authenticator->authenticate($token);
            $row = $this->connection->fetchAssociative(
                'SELECT t.id, t.user_id, t.scopes, t.permissions'
                . ' FROM sand_system_api_token t'
                . ' WHERE t.token_hash = :hash AND t.revoked_time IS NULL AND t.expire_time > CURRENT_TIMESTAMP',
                ['hash' => hash('sha256', $token)],
            );
            if (!is_array($row) || !is_numeric($row['user_id'] ?? null) || (string) (int) $row['user_id'] !== $user->id) {
                return null;
            }
            $scopes = $this->jsonList($row['scopes'] ?? null);
            $permissions = $this->jsonList($row['permissions'] ?? null);
            if ($scopes === null || $permissions === null) {
                return null;
            }
            if (!is_numeric($row['id'] ?? null)) {
                return null;
            }

            return new McpIdentity('user:' . (int) $row['user_id'], 'api-token-' . (int) $row['id'], $scopes, $permissions);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string>|null */
    private function jsonList(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            $decoded = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }
        $result = [];
        foreach ($decoded as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 96) {
                return null;
            }
            $result[] = $item;
        }

        return $result;
    }
}
