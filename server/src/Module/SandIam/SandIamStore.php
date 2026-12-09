<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * SandIAM 数据访问口。所有 SQL 显式列名、参数绑定；
 * 授权码核销与 Refresh Token 轮换的状态翻转由数据库原子条件兜底。
 *
 * @phpstan-type DbRow array<string, mixed>
 */
final class SandIamStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    /** @return array<string, mixed> */
    public function createTenant(string $code, string $name): array
    {
        $id = SnowflakeRuntime::next();
        $this->connection->insert('iam_tenant', [
            'id' => $id,
            'code' => $code,
            'name' => $name,
            'status' => 1,
            'create_time' => $this->dbTime(),
            'update_time' => $this->dbTime(),
        ]);

        return ['id' => $id, 'code' => $code, 'name' => $name, 'status' => 1];
    }

    /** @return array<string, mixed>|null */
    public function tenantByCode(string $code): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, code, name, status, create_time, update_time, delete_time FROM iam_tenant WHERE code = :code',
            ['code' => $code],
        ));
    }

    /** @return array<string, mixed>|null */
    public function tenantById(int $tenantId): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, code, name, status, create_time, update_time, delete_time FROM iam_tenant WHERE id = :id',
            ['id' => $tenantId],
        ));
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string> $allowedScopes
     * @return array<string, mixed>
     */
    public function createApplication(
        int $tenantId,
        string $name,
        ?string $secretHash,
        array $redirectUris,
        bool $mustPkce,
        array $allowedScopes,
    ): array {
        $id = SnowflakeRuntime::next();
        $clientId = 'siam_client_' . bin2hex(random_bytes(16));
        $this->connection->insert('iam_application', [
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => $name,
            'client_id' => $clientId,
            'client_secret_hash' => $secretHash,
            'redirect_uris' => $this->jsonEncode($redirectUris),
            'allowed_scopes' => $this->jsonEncode($allowedScopes),
            'must_pkce' => $mustPkce,
            'access_ttl_seconds' => 900,
            'refresh_ttl_seconds' => 2592000,
            'status' => 1,
            'version' => 1,
            'create_time' => $this->dbTime(),
            'update_time' => $this->dbTime(),
        ]);
        $row = $this->applicationByClientId($clientId);
        if ($row === null) {
            throw new \RuntimeException('Application row missing after create');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function applicationByClientId(string $clientId): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, tenant_id, name, client_id, client_secret_hash, redirect_uris, allowed_scopes, must_pkce,'
            . ' access_ttl_seconds, refresh_ttl_seconds, status, version, create_time, update_time, delete_time'
            . ' FROM iam_application WHERE client_id = :client_id',
            ['client_id' => $clientId],
        ));
    }

    /** @return array<string, mixed> */
    public function createEndUser(
        int $tenantId,
        string $loginName,
        string $displayName,
        ?string $email,
        ?string $phone,
    ): array {
        $id = SnowflakeRuntime::next();
        $this->connection->insert('iam_end_user', [
            'id' => $id,
            'tenant_id' => $tenantId,
            'login_name' => $loginName,
            'display_name' => $displayName,
            'email' => $email,
            'phone' => $phone,
            'state' => 'active',
            'frozen_reason' => null,
            'authz_version' => 1,
            'create_time' => $this->dbTime(),
            'update_time' => $this->dbTime(),
        ]);
        $row = $this->endUserById($id);
        if ($row === null) {
            throw new \RuntimeException('End user row missing after create');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function endUserByLogin(int $tenantId, string $loginName): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, tenant_id, login_name, display_name, email, phone, state, frozen_reason, authz_version,'
            . ' last_login_time, create_time, update_time, delete_time'
            . ' FROM iam_end_user WHERE tenant_id = :tenant_id AND login_name = :login_name',
            ['tenant_id' => $tenantId, 'login_name' => $loginName],
        ));
    }

    /** @return array<string, mixed>|null */
    public function endUserById(int $userId): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, tenant_id, login_name, display_name, email, phone, state, frozen_reason, authz_version,'
            . ' last_login_time, create_time, update_time, delete_time'
            . ' FROM iam_end_user WHERE id = :id',
            ['id' => $userId],
        ));
    }

    /** @param array{display_name?: string, email?: ?string, phone?: ?string} $profile */
    public function updateEndUserProfile(int $userId, array $profile): void
    {
        $data = ['update_time' => $this->dbTime()];
        foreach (['display_name', 'email', 'phone'] as $field) {
            if (array_key_exists($field, $profile)) {
                $data[$field] = $profile[$field];
            }
        }
        $this->connection->update('iam_end_user', $data, ['id' => $userId]);
    }

    public function markEndUserLogin(int $userId, ?string $loginTime = null): void
    {
        $this->connection->update('iam_end_user', [
            'last_login_time' => $loginTime ?? $this->dbTime(),
            'update_time' => $this->dbTime(),
        ], ['id' => $userId]);
    }

    public function freezeEndUser(int $userId, string $reason): void
    {
        $this->connection->executeStatement(
            'UPDATE iam_end_user SET state = :state, frozen_reason = :reason,'
            . ' authz_version = authz_version + 1, update_time = :updated'
            . ' WHERE id = :id AND state = :expected',
            [
                'state' => 'frozen',
                'reason' => mb_substr($reason, 0, 128),
                'updated' => $this->dbTime(),
                'id' => $userId,
                'expected' => 'active',
            ],
        );
    }

    /** @return array<string, mixed> */
    public function createPasswordCredential(int $userId, string $passwordHash): array
    {
        $id = SnowflakeRuntime::next();
        $this->connection->insert('iam_user_credential', [
            'id' => $id,
            'user_id' => $userId,
            'credential_type' => 'password',
            'secret_hash' => $passwordHash,
            'label' => 'main',
            'is_primary' => true,
            'create_time' => $this->dbTime(),
            'update_time' => $this->dbTime(),
        ]);
        $row = $this->passwordCredentialByUser($userId);
        if ($row === null) {
            throw new \RuntimeException('Password credential row missing after create');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function passwordCredentialByUser(int $userId): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, user_id, credential_type, secret_hash, label, is_primary, last_used_time, create_time, update_time, delete_time'
            . ' FROM iam_user_credential'
            . ' WHERE user_id = :user_id AND credential_type = :type AND label = :label AND delete_time IS NULL',
            ['user_id' => $userId, 'type' => 'password', 'label' => 'main'],
        ));
    }

    public function touchPasswordCredential(int $credentialId): void
    {
        $this->connection->update('iam_user_credential', [
            'last_used_time' => $this->dbTime(),
            'update_time' => $this->dbTime(),
        ], ['id' => $credentialId]);
    }

    /** @return array<string, mixed> */
    public function createAuthorizationCode(
        int $tenantId,
        int $applicationId,
        int $userId,
        string $codeHash,
        string $redirectUri,
        string $scope,
        string $codeChallenge,
        ?string $nonce,
        int $ttlSeconds,
        string $authTime,
    ): array {
        $id = SnowflakeRuntime::next();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->connection->insert('iam_authorization_code', [
            'id' => $id,
            'tenant_id' => $tenantId,
            'application_id' => $applicationId,
            'user_id' => $userId,
            'code_hash' => $codeHash,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'code_challenge' => $codeChallenge,
            'challenge_method' => 'S256',
            'nonce' => $nonce,
            'auth_time' => $authTime,
            'expire_time' => $this->dbTime($now->modify('+' . $ttlSeconds . ' seconds')),
            'consumed_time' => null,
            'create_time' => $this->dbTime($now),
            'update_time' => $this->dbTime($now),
        ]);
        $row = $this->authorizationCodeByHash($codeHash);
        if ($row === null) {
            throw new \RuntimeException('Authorization code row missing after create');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function authorizationCodeByHash(string $codeHash): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, tenant_id, application_id, user_id, code_hash, redirect_uri, scope, code_challenge,'
            . ' challenge_method, nonce, auth_time, expire_time, consumed_time, create_time, update_time'
            . ' FROM iam_authorization_code WHERE code_hash = :hash',
            ['hash' => $codeHash],
        ));
    }

    /**
     * 原子核销：只有 consumed_time 仍为空的一行能被翻转；并发重放会拿到 0 行变更。
     *
     * @return array<string, mixed>|null
     */
    public function consumeAuthorizationCode(string $codeHash): ?array
    {
        $now = $this->dbTime();
        $changed = $this->connection->executeStatement(
            'UPDATE iam_authorization_code SET consumed_time = :consumed, update_time = :updated'
            . ' WHERE code_hash = :hash AND consumed_time IS NULL',
            ['consumed' => $now, 'updated' => $now, 'hash' => $codeHash],
        );
        if ($changed !== 1) {
            return null;
        }

        return $this->authorizationCodeByHash($codeHash);
    }

    /** @return array<string, mixed> */
    public function createTokenFamily(int $tenantId, int $applicationId, int $userId, string $scope, ?string $authTime = null): array
    {
        $id = SnowflakeRuntime::next();
        $now = $this->dbTime();
        $this->connection->insert('iam_token_family', [
            'id' => $id,
            'tenant_id' => $tenantId,
            'application_id' => $applicationId,
            'user_id' => $userId,
            'scope' => $scope,
            'state' => 'active',
            'revoked_reason' => null,
            'auth_time' => $authTime ?? $now,
            'revoke_time' => null,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $row = $this->tokenFamilyById($id);
        if ($row === null) {
            throw new \RuntimeException('Token family row missing after create');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function tokenFamilyById(int $familyId): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, tenant_id, application_id, user_id, scope, state, revoked_reason, auth_time, revoke_time, create_time, update_time'
            . ' FROM iam_token_family WHERE id = :id',
            ['id' => $familyId],
        ));
    }

    /** @return array<string, mixed> */
    public function createRefreshToken(int $familyId, ?int $parentId, string $tokenHash, int $ttlSeconds): array
    {
        $id = SnowflakeRuntime::next();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->connection->insert('iam_refresh_token', [
            'id' => $id,
            'family_id' => $familyId,
            'parent_id' => $parentId,
            'token_hash' => $tokenHash,
            'state' => 'active',
            'expire_time' => $this->dbTime($now->modify('+' . $ttlSeconds . ' seconds')),
            'rotated_time' => null,
            'revoked_time' => null,
            'create_time' => $this->dbTime($now),
            'update_time' => $this->dbTime($now),
        ]);
        $row = $this->refreshTokenByHash($tokenHash);
        if ($row === null) {
            throw new \RuntimeException('Refresh token row missing after create');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function refreshTokenByHash(string $tokenHash): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, family_id, parent_id, token_hash, state, expire_time, rotated_time, revoked_time, create_time, update_time'
            . ' FROM iam_refresh_token WHERE token_hash = :hash',
            ['hash' => $tokenHash],
        ));
    }

    /** 只有 active 行能翻转成 rotated；返回 0 说明并发轮换或已重放。 */
    public function markRefreshRotated(int $tokenId): bool
    {
        $now = $this->dbTime();

        return $this->connection->executeStatement(
            'UPDATE iam_refresh_token SET state = :state, rotated_time = :rotated, update_time = :updated'
            . ' WHERE id = :id AND state = :expected',
            ['state' => 'rotated', 'rotated' => $now, 'updated' => $now, 'id' => $tokenId, 'expected' => 'active'],
        ) === 1;
    }

    public function revokeTokenFamily(int $familyId, string $reason): void
    {
        $now = $this->dbTime();
        $this->connection->executeStatement(
            'UPDATE iam_token_family SET state = :state, revoked_reason = :reason, revoke_time = :time, update_time = :time'
            . ' WHERE id = :id AND state = :expected',
            ['state' => 'revoked', 'reason' => $reason, 'time' => $now, 'id' => $familyId, 'expected' => 'active'],
        );
        $this->connection->executeStatement(
            'UPDATE iam_refresh_token SET state = :state, revoked_time = :time, update_time = :time'
            . ' WHERE family_id = :family_id AND state <> :state',
            ['state' => 'revoked', 'time' => $now, 'family_id' => $familyId],
        );
    }

    public function revokeUserTokenFamilies(int $userId, string $reason): void
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT id FROM iam_token_family WHERE user_id = :user_id AND state = :state',
            ['user_id' => $userId, 'state' => 'active'],
        );
        foreach ($rows as $familyId) {
            $this->revokeTokenFamily(IamSql::int($familyId), $reason);
        }
    }

    /** @return array<string, mixed>|null */
    public function activeSigningKey(): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, kid, algorithm, public_jwk, private_key_encrypted, state, create_time, update_time'
            . ' FROM iam_signing_key WHERE state = :state ORDER BY create_time DESC, id DESC LIMIT 1',
            ['state' => 'active'],
        ));
    }

    /** @return array<string, mixed>|null */
    public function signingKeyByKid(string $kid): ?array
    {
        return IamSql::row($this->connection->fetchAssociative(
            'SELECT id, kid, algorithm, public_jwk, private_key_encrypted, state, create_time, update_time'
            . ' FROM iam_signing_key WHERE kid = :kid AND state IN (:active, :retired)',
            ['kid' => $kid, 'active' => 'active', 'retired' => 'retired'],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function publicSigningKeys(): array
    {
        $rows = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT id, kid, algorithm, public_jwk, private_key_encrypted, state, create_time, update_time'
            . ' FROM iam_signing_key WHERE state IN (:active, :retired) ORDER BY create_time DESC, id DESC',
            ['active' => 'active', 'retired' => 'retired'],
        ) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function createSigningKey(string $kid, string $publicJwk, string $privateKeyEncrypted): array
    {
        $id = SnowflakeRuntime::next();
        $now = $this->dbTime();
        $this->connection->insert('iam_signing_key', [
            'id' => $id,
            'kid' => $kid,
            'algorithm' => 'RS256',
            'public_jwk' => $publicJwk,
            'private_key_encrypted' => $privateKeyEncrypted,
            'state' => 'active',
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $row = IamSql::row($this->connection->fetchAssociative(
            'SELECT id, kid, algorithm, public_jwk, private_key_encrypted, state, create_time, update_time'
            . ' FROM iam_signing_key WHERE kid = :kid',
            ['kid' => $kid],
        ));
        if ($row === null) {
            throw new \RuntimeException('Signing key row missing after create');
        }

        return $row;
    }

    public function dbTime(?\DateTimeImmutable $time = null): string
    {
        $time ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this->sqlDialect()->formatTime($time);
    }

    /** @param list<string> $values */
    private function jsonEncode(array $values): string
    {
        $json = json_encode($values, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('JSON encoding failed');
        }

        return $json;
    }

    private function sqlDialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
