<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/** SandIAM 应用客户端自管理；所有写操作要求访问令牌带 iam:client:write。 */
final class ClientAdminService
{
    public function __construct(
        private readonly SandIamStore $store,
        private readonly PasswordUserService $users,
    ) {
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string>|null $scopes
     * @return array{application:array<string,mixed>,client_secret:string}
     */
    public function create(string $accessToken, string $tenantCode, string $name, array $redirectUris, bool $publicClient, ?array $scopes): array
    {
        $authenticated = $this->requireClientWriter($accessToken);
        $tenant = $this->store->tenantByCode($tenantCode);
        if ($tenant === null || IamSql::int($tenant['id']) !== IamSql::int($authenticated['user']['tenant_id'])) {
            throw SandIamException::forbidden(ErrorText::detail('iam_tenant_unavailable'));
        }

        return $this->users->createApplication($tenantCode, $name, $redirectUris, $publicClient, $scopes);
    }

    /** @return list<array<string,mixed>> */
    public function list(string $accessToken): array
    {
        $authenticated = $this->requireClientWriter($accessToken);
        $rows = $this->store->applicationsByTenant(IamSql::int($authenticated['user']['tenant_id']));
        $result = [];
        foreach ($rows as $row) {
            $result[] = $this->publicApplication($row);
        }

        return $result;
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string> $scopes
     * @return array<string,mixed>
     */
    public function update(string $accessToken, string $clientId, string $name, array $redirectUris, array $scopes): array
    {
        $authenticated = $this->requireClientWriter($accessToken);
        $application = $this->requireOwnedApplication($authenticated, $clientId);
        foreach ($redirectUris as $uri) {
            $this->users->assertRedirectUri($uri);
        }
        if ($redirectUris === []) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_redirect_required'));
        }
        $normalized = ScopePolicy::normalize($scopes);
        $this->store->updateApplication(IamSql::int($application['id']), $name, $redirectUris, $normalized);
        $current = $this->users->requireApplication($clientId);

        return $this->publicApplication($current);
    }

    /** @return array{client_id:string,client_secret:string} */
    public function rotateSecret(string $accessToken, string $clientId): array
    {
        $authenticated = $this->requireClientWriter($accessToken);
        $application = $this->requireOwnedApplication($authenticated, $clientId);
        if (($application['client_secret_hash'] ?? null) === null) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_public_secret_forbidden'));
        }
        $secret = 'siam_secret_' . bin2hex(random_bytes(24));
        $this->store->rotateApplicationSecret(IamSql::int($application['id']), password_hash($secret, PASSWORD_ARGON2ID));

        return ['client_id' => $clientId, 'client_secret' => $secret];
    }

    /** @return array{claims:array<string,mixed>,user:array<string,mixed>,family:array<string,mixed>} */
    private function requireClientWriter(string $accessToken): array
    {
        $authenticated = $this->users->authenticateAccessToken($accessToken);
        ScopePolicy::assertClaim($authenticated['claims'], ScopePolicy::CLIENT_WRITE);

        return $authenticated;
    }

    /**
     * @param array{claims:array<string,mixed>,user:array<string,mixed>,family:array<string,mixed>} $authenticated
     * @return array<string,mixed>
     */
    private function requireOwnedApplication(array $authenticated, string $clientId): array
    {
        $application = $this->users->requireApplication($clientId);
        if (IamSql::int($application['tenant_id']) !== IamSql::int($authenticated['user']['tenant_id'])) {
            throw SandIamException::forbidden(ErrorText::detail('iam_forbidden'));
        }

        return $application;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function publicApplication(array $row): array
    {
        $redirectUris = json_decode(IamSql::str($row['redirect_uris']), true);
        if (!is_array($redirectUris)) {
            $redirectUris = [];
        }

        return [
            'client_id' => IamSql::str($row['client_id']),
            'name' => IamSql::str($row['name']),
            'redirect_uris' => $redirectUris,
            'allowed_scopes' => ScopePolicy::applicationScopes($row),
            'must_pkce' => IamSql::bool($row['must_pkce']),
            'status' => IamSql::int($row['status']),
            'version' => IamSql::int($row['version']),
            'create_time' => IamSql::str($row['create_time']),
            'update_time' => IamSql::str($row['update_time']),
        ];
    }
}
