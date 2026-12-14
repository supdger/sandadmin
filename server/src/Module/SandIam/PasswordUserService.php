<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/**
 * SandIAM 产品用户注册、登录、冻结与资料管理。
 * 密码只经 Argon2id 哈希进 iam_user_credential，绝不写平台后台用户表。
 */
final class PasswordUserService
{
    /** 登录失败统一消耗的常量 Argon2id 哈希；哈希本身有效，校验结果永不作为放行依据。 */
    private const DUMMY_PASSWORD_HASH = '$argon2id$' . 'v=19' . '$' . 'm=65536,t=4,p=1$'
        . 'TjVDb0UwZk1Gd0VsbU56Zw'
        . '$'
        . 'Hq8I3TDeM4RtN+oYPvP6V4r7Bb4CrG2RGnymgy7vErY';

    public function __construct(
        private readonly SandIamStore $store,
        private readonly AccessTokenIssuer $tokens,
        private readonly PasswordResetMailer $passwordResetMailer,
    ) {
    }

    /** @return array<string, mixed> */
    public function createTenant(string $code, string $name): array
    {
        if (preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $code) !== 1) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_tenant_code_invalid'));
        }
        if ($this->store->tenantByCode($code) !== null) {
            throw SandIamException::conflict(ErrorText::detail('iam_tenant_code_taken'));
        }

        return $this->store->createTenant($code, $name);
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string>|null $allowedScopes
     * @return array{application:array<string,mixed>,client_secret:string}
     */
    public function createApplication(
        string $tenantCode,
        string $name,
        array $redirectUris,
        bool $publicClient = false,
        ?array $allowedScopes = null,
    ): array {
        $tenant = $this->requireTenant($tenantCode);
        foreach ($redirectUris as $uri) {
            $this->assertRedirectUri($uri);
        }
        if ($redirectUris === []) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_redirect_required'));
        }
        $secret = $publicClient ? null : 'siam_secret_' . bin2hex(random_bytes(24));
        $hash = $secret === null ? null : password_hash($secret, PASSWORD_ARGON2ID);
        $application = $this->store->createApplication(
            IamSql::int($tenant['id']),
            $name,
            $hash,
            $redirectUris,
            true,
            ScopePolicy::normalize($allowedScopes ?? ScopePolicy::OIDC_SCOPES),
        );

        return ['application' => $application, 'client_secret' => $secret ?? ''];
    }

    /**
     * @return array{user:array<string,mixed>}
     */
    public function register(string $tenantCode, string $loginName, string $password, string $displayName, ?string $email = null, ?string $phone = null): array
    {
        $tenant = $this->requireTenant($tenantCode);
        $loginName = strtolower(trim($loginName));
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{2,63}$/', $loginName) !== 1) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_login_name_invalid'));
        }
        $this->assertPassword($password);
        if ($this->store->endUserByLogin(IamSql::int($tenant['id']), $loginName) !== null) {
            throw SandIamException::conflict(ErrorText::detail('iam_login_name_taken'));
        }
        $user = $this->store->connection()->transactional(function () use ($tenant, $loginName, $displayName, $email, $phone, $password): array {
            $created = $this->store->createEndUser(IamSql::int($tenant['id']), $loginName, $displayName, $email, $phone);
            $this->store->createPasswordCredential(IamSql::int($created['id']), password_hash($password, PASSWORD_ARGON2ID));

            return $created;
        });

        $public = $this->publicUser($user);
        $public['tenant_code'] = IamSql::str($tenant['code']);

        return ['user' => $public];
    }

    /**
     * 第一方产品用户登录。它不是平台后台登录，也不写 sand_system_session；
     * 成功返回 SandIAM 独立 issuer/audience 的访问令牌与 Refresh Token。
     *
     * @return array{user:array<string,mixed>,access_token:string,refresh_token:string,token_type:string,expires_in:int}
     */
    public function login(string $tenantCode, string $clientId, string $loginName, string $password): array
    {
        $tenant = $this->requireTenant($tenantCode);
        $application = $this->requireApplication($clientId);
        if (IamSql::int($application['tenant_id']) !== IamSql::int($tenant['id'])) {
            throw SandIamException::invalidClient();
        }
        $verified = $this->verifyPasswordLogin($tenantCode, $loginName, $password);
        $user = $verified['user'];
        $authenticatedAt = IamSql::str($verified['auth_time']);
        $scopes = ScopePolicy::applicationScopes($application);
        $scope = ScopePolicy::format($scopes);
        $family = $this->store->createTokenFamily(
            IamSql::int($tenant['id']),
            IamSql::int($application['id']),
            IamSql::int($user['id']),
            $scope,
            $authenticatedAt,
        );
        $refreshToken = $this->mintRefreshToken();
        $this->store->createRefreshToken(
            IamSql::int($family['id']),
            null,
            $this->tokenHash($refreshToken),
            IamSql::int($application['refresh_ttl_seconds']),
        );
        $access = $this->tokens->issue(
            $user,
            $application,
            $family,
            $scope,
            IamSql::int($application['access_ttl_seconds']),
        );

        return [
            'user' => $this->publicUser($user, $scopes),
            'access_token' => $access['access_token'],
            'refresh_token' => $refreshToken,
            'token_type' => 'Bearer',
            'expires_in' => $access['expires_in'],
        ];
    }

    /**
     * 校验租户、登录名与密码；成功时更新密码凭据使用时间和登录时间。
     *
     * @return array{tenant:array<string,mixed>,user:array<string,mixed>,credential:array<string,mixed>,auth_time:string}
     */
    public function verifyPasswordLogin(string $tenantCode, string $loginName, string $password): array
    {
        $tenant = $this->requireTenant($tenantCode);
        $user = $this->store->endUserByLogin(IamSql::int($tenant['id']), strtolower(trim($loginName)));
        $userActive = $user !== null && IamSql::str($user['state']) === 'active';
        $credential = $userActive ? $this->store->passwordCredentialByUser(IamSql::int($user['id'])) : null;
        $passwordHash = $credential === null
            ? self::DUMMY_PASSWORD_HASH
            : IamSql::str($credential['secret_hash']);
        $passwordMatches = password_verify($password, $passwordHash);
        if (!$userActive || $credential === null || !$passwordMatches) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_failed'));
        }
        $authenticatedAt = $this->store->dbTime();
        $this->store->touchPasswordCredential(IamSql::int($credential['id']));
        $this->store->markEndUserLogin(IamSql::int($user['id']), $authenticatedAt);

        return ['tenant' => $tenant, 'user' => $user, 'credential' => $credential, 'auth_time' => $authenticatedAt];
    }

    /**
     * 创建找回密码一次性票据。返回票据只供服务层测试与投递通道使用，HTTP 响应绝不回显。
     *
     * @return array{created:bool,reset_token:?string}
     */
    public function requestPasswordReset(string $tenantCode, string $loginName): array
    {
        $tenant = $this->store->tenantByCode($tenantCode);
        if ($tenant === null || IamSql::int($tenant['status']) !== 1) {
            return ['created' => false, 'reset_token' => null];
        }
        $user = $this->store->endUserByLogin(IamSql::int($tenant['id']), strtolower(trim($loginName)));
        if ($user === null || IamSql::str($user['state']) !== 'active') {
            return ['created' => false, 'reset_token' => null];
        }
        $token = 'siam_pr_' . bin2hex(random_bytes(32));
        $this->store->createPasswordReset(
            IamSql::int($tenant['id']),
            IamSql::int($user['id']),
            $this->tokenHash($token),
            1800,
        );
        if (($user['email'] ?? null) !== null) {
            $this->passwordResetMailer->send(IamSql::str($user['email']), IamSql::str($user['login_name']), $token);
        }

        return ['created' => true, 'reset_token' => $token];
    }

    public function resetPassword(string $tenantCode, string $loginName, string $resetToken, string $password): void
    {
        $this->assertPassword($password);
        $tenant = $this->requireTenant($tenantCode);
        $user = $this->store->endUserByLogin(IamSql::int($tenant['id']), strtolower(trim($loginName)));
        if ($user === null || IamSql::str($user['state']) !== 'active') {
            throw SandIamException::invalidGrant(ErrorText::detail('iam_reset_token_invalid'));
        }
        $this->store->connection()->transactional(function () use ($tenant, $user, $resetToken, $password): void {
            $row = $this->store->consumePasswordReset($this->tokenHash($resetToken));
            if ($row === null
                || IamSql::int($row['tenant_id']) !== IamSql::int($tenant['id'])
                || IamSql::int($row['user_id']) !== IamSql::int($user['id'])
                || IamSql::timeStamp($row['expire_time']) <= time()
            ) {
                throw SandIamException::invalidGrant(ErrorText::detail('iam_reset_token_invalid'));
            }
            $credential = $this->store->passwordCredentialByUser(IamSql::int($user['id']));
            if ($credential === null) {
                throw SandIamException::invalidGrant(ErrorText::detail('iam_reset_token_invalid'));
            }
            $this->store->updatePasswordCredential(IamSql::int($credential['id']), password_hash($password, PASSWORD_ARGON2ID));
            $this->store->bumpEndUserAuthz(IamSql::int($user['id']));
            $this->store->consumeUserCodes(IamSql::int($user['id']));
            $this->store->revokeUserTokenFamilies(IamSql::int($user['id']), 'password_reset');
            $this->store->offlineUserPortalSessions(IamSql::int($user['id']));
        });
    }

    /** @return array{claims:array<string,mixed>,user:array<string,mixed>,family:array<string,mixed>} */
    public function authenticateAccessToken(string $token): array
    {
        $claims = $this->tokens->verify($token);
        $family = $this->store->tokenFamilyById(IamSql::int($claims['family_id'] ?? null));
        if ($family === null || IamSql::str($family['state']) !== 'active') {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_state_stale'));
        }
        $tenant = $this->store->tenantById(IamSql::int($family['tenant_id']));
        if ($tenant === null || IamSql::int($tenant['status']) !== 1) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_tenant_unavailable'));
        }
        $user = $this->store->endUserById(IamSql::int($claims['sub'] ?? null));
        if ($user === null || IamSql::str($user['state']) !== 'active') {
            throw SandIamException::unauthorized(ErrorText::detail('iam_user_unavailable'));
        }
        if (IamSql::int($user['authz_version']) !== IamSql::int($claims['authz_version'] ?? null)) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_state_stale'));
        }

        return ['claims' => $claims, 'user' => $user, 'family' => $family];
    }

    /**
     * @param array{display_name?: string, email?: ?string, phone?: ?string} $profile
     * @return array<string,mixed>
     */
    public function updateProfile(string $accessToken, array $profile): array
    {
        $authenticated = $this->authenticateAccessToken($accessToken);
        ScopePolicy::assertClaim($authenticated['claims'], ScopePolicy::USER_WRITE);
        $userId = IamSql::int($authenticated['user']['id']);
        if (isset($profile['display_name']) && trim((string) $profile['display_name']) === '') {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_display_name_required'));
        }
        $this->store->updateEndUserProfile($userId, $profile);
        $user = $this->store->endUserById($userId);
        if ($user === null) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_user_unavailable'));
        }

        return $this->publicUser($user, ScopePolicy::claimScopes($authenticated['claims']));
    }

    public function freeze(int $userId, string $reason): void
    {
        $this->store->connection()->transactional(function () use ($userId, $reason): void {
            $this->store->freezeEndUser($userId, $reason);
            $this->store->revokeUserTokenFamilies($userId, 'user_frozen');
        });
    }

    /** @return array<string, mixed> */
    public function requireApplication(string $clientId): array
    {
        $application = $this->store->applicationByClientId($clientId);
        if ($application === null || IamSql::int($application['status']) !== 1) {
            throw SandIamException::invalidClient();
        }
        $tenant = $this->store->tenantById(IamSql::int($application['tenant_id']));
        if ($tenant === null || IamSql::int($tenant['status']) !== 1) {
            throw SandIamException::invalidClient();
        }

        return $application;
    }

    /** @param array<string,mixed> $application */
    public function assertClientSecret(array $application, ?string $secret): void
    {
        $hash = $application['client_secret_hash'] ?? null;
        if ($hash === null) {
            return;
        }
        if (!is_string($secret) || $secret === '' || !password_verify($secret, IamSql::str($hash))) {
            throw SandIamException::invalidClient();
        }
    }

    public function assertRedirectUri(string $uri): void
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment'])) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_redirect_invalid'));
        }
        $scheme = strtolower(IamSql::str($parts['scheme']));
        $host = strtolower(IamSql::str($parts['host']));
        $isLoopbackHttp = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !$isLoopbackHttp) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_redirect_https_required'));
        }
    }

    public function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function mintRefreshToken(): string
    {
        return 'siam_rt_' . bin2hex(random_bytes(32));
    }

    /** @return array<string, mixed> */
    private function requireTenant(string $code): array
    {
        $tenant = $this->store->tenantByCode($code);
        if ($tenant === null || IamSql::int($tenant['status']) !== 1) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_tenant_unavailable'));
        }

        return $tenant;
    }

    private function assertPassword(string $password): void
    {
        if (strlen($password) < 12 || strlen($password) > 128) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_password_length_invalid'));
        }
    }

    /**
     * @param array<string,mixed> $user
     * @param list<string>|null $scopes null 表示注册响应按用户刚提交的资料回显
     * @return array<string,mixed>
     */
    private function publicUser(array $user, ?array $scopes = null): array
    {
        $canReadEmail = $scopes === null || in_array(ScopePolicy::EMAIL, $scopes, true);
        $canReadPhone = $scopes === null || in_array(ScopePolicy::PHONE, $scopes, true);

        return [
            'id' => (string) IamSql::int($user['id']),
            'tenant_id' => (string) IamSql::int($user['tenant_id']),
            'login_name' => IamSql::str($user['login_name']),
            'display_name' => IamSql::str($user['display_name']),
            'email' => $canReadEmail && ($user['email'] ?? null) !== null ? IamSql::str($user['email']) : null,
            'phone' => $canReadPhone && ($user['phone'] ?? null) !== null ? IamSql::str($user['phone']) : null,
            'state' => IamSql::str($user['state']),
        ];
    }
}
