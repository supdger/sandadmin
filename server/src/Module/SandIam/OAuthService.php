<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/**
 * OAuth 2.0 / OIDC 核心协议引擎：Authorization Code + PKCE、
 * 授权码原子一次性核销、Refresh Token 轮换与重放整族吊销。
 */
final class OAuthService
{
    public function __construct(
        private readonly SandIamStore $store,
        private readonly PasswordUserService $users,
        private readonly AccessTokenIssuer $tokens,
        private readonly SandIamConfig $config,
    ) {
    }

    /**
     * Bearer 授权码链路保留给第一方程序化客户端；浏览器门户链路走 authorizePortal，
     * 后者必须经过独立门户会话与授权同意记录。
     *
     * @param array<string, mixed> $input
     * @return array{redirect_uri:string,code:string,state:?string}
     */
    public function authorize(array $input, string $accessToken): array
    {
        $validated = $this->validateAuthorizeInput($input);
        $authenticated = $this->users->authenticateAccessToken($accessToken);
        $claims = $authenticated['claims'];
        ScopePolicy::assertClaim($claims, ScopePolicy::OPENID);
        if (($claims['client_id'] ?? null) !== $validated['client_id']) {
            throw SandIamException::forbidden(ErrorText::detail('iam_client_mismatch'));
        }
        try {
            ScopePolicy::assertAllowed($validated['scopes'], ScopePolicy::claimScopes($claims));
        } catch (SandIamException $error) {
            if ($error->oauthError === 'invalid_scope') {
                throw SandIamException::invalidScope($error->getMessage(), $validated['redirect_uri'], $validated['state']);
            }
            throw $error;
        }
        $authTime = IamSql::str($authenticated['family']['auth_time'] ?? null);
        if ($authTime === '') {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_state_stale'));
        }

        return $this->finishAuthorize($validated, $authenticated['user'], $authTime);
    }

    /**
     * 门户用户明确同意后的授权码签发。调用方必须先经 PortalSessionService 认证。
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{redirect_uri:string,code:string,state:?string}
     */
    public function authorizePortal(array $input, array $user, string $authTime): array
    {
        $validated = $this->validateAuthorizeInput($input);
        $this->assertPortalConsent(
            IamSql::int($validated['application']['id']),
            IamSql::int($user['id']),
            $validated['scopes'],
            $validated['redirect_uri'],
            $validated['state'],
        );

        return $this->finishAuthorize($validated, $user, $authTime);
    }

    /**
     * prompt=none 不允许打开任何浏览器交互；这里只向已验证白名单回调写标准错误。
     *
     * @param array<string,mixed> $input
     */
    public function buildInteractionRedirect(array $input, string $error): ?string
    {
        if (($this->optionalString($input, 'prompt') ?? '') !== 'none') {
            return null;
        }
        $validated = $this->validateAuthorizeInput($input);
        $query = ['error' => $error];
        if ($validated['state'] !== null) {
            $query['state'] = $validated['state'];
        }
        $separator = str_contains($validated['redirect_uri'], '?') ? '&' : '?';

        return $validated['redirect_uri'] . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     * @return array{client_id:string,name:string,scopes:list<string>,consent_required:bool}
     */
    public function consentStatus(array $input, array $user): array
    {
        $clientId = $this->requiredString($input, 'client_id');
        $scope = $this->optionalString($input, 'scope') ?? 'openid profile';
        $redirectUri = $this->requiredString($input, 'redirect_uri');
        $application = $this->users->requireApplication($clientId);
        if (IamSql::int($application['tenant_id']) !== IamSql::int($user['tenant_id'])) {
            throw SandIamException::forbidden(ErrorText::detail('iam_client_mismatch'));
        }
        if (!in_array($redirectUri, $this->redirectUris($application), true)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_redirect_not_whitelisted'));
        }
        $scopes = ScopePolicy::parse($scope);
        if (!in_array(ScopePolicy::OPENID, $scopes, true)) {
            throw SandIamException::invalidScope(ErrorText::detail('iam_scope_openid_required'));
        }
        ScopePolicy::assertAllowed($scopes, ScopePolicy::applicationScopes($application));
        $consent = $this->store->consentByApplicationUser(IamSql::int($application['id']), IamSql::int($user['id']));
        $required = true;
        if ($consent !== null && IamSql::str($consent['state']) === 'active') {
            $granted = ScopePolicy::parse(IamSql::str($consent['scope']));
            $required = !$this->scopesCovered($scopes, $granted);
        }

        return [
            'client_id' => $clientId,
            'name' => IamSql::str($application['name']),
            'scopes' => $scopes,
            'consent_required' => $required,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $user
     */
    public function approveConsent(array $input, array $user): void
    {
        $status = $this->consentStatus($input, $user);
        $application = $this->users->requireApplication($status['client_id']);
        $existing = $this->store->consentByApplicationUser(IamSql::int($application['id']), IamSql::int($user['id']));
        $scopes = $status['scopes'];
        if ($existing !== null && IamSql::str($existing['state']) === 'active') {
            foreach (ScopePolicy::parse(IamSql::str($existing['scope'])) as $scope) {
                if (!in_array($scope, $scopes, true)) {
                    $scopes[] = $scope;
                }
            }
        }
        $this->store->upsertUserConsent(
            IamSql::int($user['tenant_id']),
            IamSql::int($application['id']),
            IamSql::int($user['id']),
            ScopePolicy::format($scopes),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function token(array $input): array
    {
        $clientId = $this->requiredString($input, 'client_id');
        $application = $this->users->requireApplication($clientId);
        $secret = $this->optionalString($input, 'client_secret');
        $this->users->assertClientSecret($application, $secret);
        $grantType = $this->requiredString($input, 'grant_type');

        return match ($grantType) {
            'authorization_code' => $this->exchangeCode($application, $input),
            'refresh_token' => $this->refresh($application, $this->requiredString($input, 'refresh_token')),
            default => throw SandIamException::invalidRequest(ErrorText::detail('iam_grant_type_unsupported')),
        };
    }

    /** @return array<string,mixed> */
    public function userinfo(string $accessToken): array
    {
        try {
            $authenticated = $this->users->authenticateAccessToken($accessToken);
        } catch (SandIamException $error) {
            if ($error->status === 401) {
                throw SandIamException::invalidToken($error->getMessage());
            }
            throw $error;
        }
        $user = $authenticated['user'];
        $claims = $authenticated['claims'];
        ScopePolicy::assertClaim($claims, ScopePolicy::OPENID);
        $result = ['sub' => (string) IamSql::int($user['id'])];
        if (ScopePolicy::has($claims, ScopePolicy::PROFILE)) {
            $result['name'] = IamSql::str($user['display_name']);
            $result['preferred_username'] = IamSql::str($user['login_name']);
        }
        if (ScopePolicy::has($claims, ScopePolicy::EMAIL) && ($user['email'] ?? null) !== null) {
            $result['email'] = IamSql::str($user['email']);
        }
        if (ScopePolicy::has($claims, ScopePolicy::PHONE) && ($user['phone'] ?? null) !== null) {
            $result['phone_number'] = IamSql::str($user['phone']);
        }

        return $result;
    }

    /** @param array<string,mixed> $input */
    public function revoke(array $input): void
    {
        $application = $this->authenticatedClient($input);
        $token = $this->requiredString($input, 'token');
        $refresh = $this->store->refreshTokenByHash($this->users->tokenHash($token));
        if ($refresh !== null) {
            $family = $this->store->tokenFamilyById(IamSql::int($refresh['family_id']));
            if ($family !== null && IamSql::int($family['application_id']) === IamSql::int($application['id'])) {
                $this->store->revokeTokenFamily(IamSql::int($family['id']), 'token_revoked');
            }

            return;
        }
        try {
            $authenticated = $this->users->authenticateAccessToken($token);
        } catch (SandIamException) {
            return;
        }
        if (IamSql::int($authenticated['family']['application_id']) === IamSql::int($application['id'])) {
            $this->store->revokeTokenFamily(IamSql::int($authenticated['family']['id']), 'token_revoked');
        }
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function introspect(array $input): array
    {
        $application = $this->authenticatedClient($input);
        $token = $this->requiredString($input, 'token');
        $refresh = $this->store->refreshTokenByHash($this->users->tokenHash($token));
        if ($refresh !== null) {
            $family = $this->store->tokenFamilyById(IamSql::int($refresh['family_id']));
            if ($family === null || IamSql::int($family['application_id']) !== IamSql::int($application['id'])) {
                return ['active' => false];
            }
            $active = IamSql::str($refresh['state']) === 'active'
                && IamSql::str($family['state']) === 'active'
                && IamSql::timeStamp($refresh['expire_time']) > time();
            if (!$active) {
                return ['active' => false];
            }

            return [
                'active' => true,
                'token_type' => 'refresh_token',
                'client_id' => IamSql::str($application['client_id']),
                'sub' => (string) IamSql::int($family['user_id']),
                'tenant_id' => (string) IamSql::int($family['tenant_id']),
                'scope' => IamSql::str($family['scope']),
                'exp' => IamSql::timeStamp($refresh['expire_time']),
                'family_id' => (string) IamSql::int($family['id']),
            ];
        }
        try {
            $authenticated = $this->users->authenticateAccessToken($token);
        } catch (SandIamException) {
            return ['active' => false];
        }
        $claims = $authenticated['claims'];
        if (($claims['client_id'] ?? null) !== IamSql::str($application['client_id'])) {
            return ['active' => false];
        }

        return [
            'active' => true,
            'token_type' => 'access_token',
            'client_id' => IamSql::str($application['client_id']),
            'sub' => (string) IamSql::int($authenticated['user']['id']),
            'tenant_id' => (string) IamSql::int($authenticated['user']['tenant_id']),
            'scope' => IamSql::str($claims['scope'] ?? ''),
            'exp' => IamSql::int($claims['exp'] ?? null),
            'iat' => IamSql::int($claims['iat'] ?? null),
            'jti' => IamSql::str($claims['jti'] ?? ''),
            'family_id' => (string) IamSql::int($authenticated['family']['id']),
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{client_id:string,application:array<string,mixed>,redirect_uri:string,scope:string,scopes:list<string>,challenge:string,nonce:?string,state:?string}
     */
    private function validateAuthorizeInput(array $input): array
    {
        $clientId = $this->requiredString($input, 'client_id');
        $redirectUri = $this->requiredString($input, 'redirect_uri');
        $responseType = $this->requiredString($input, 'response_type');
        $scope = $this->optionalString($input, 'scope') ?? 'openid profile';
        $state = $this->optionalExactString($input, 'state');
        $nonce = $this->optionalExactString($input, 'nonce');
        if ($nonce !== null && strlen($nonce) > 255) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_format_invalid', ['key' => 'nonce']));
        }
        $challenge = $this->requiredString($input, 'code_challenge');
        $method = $this->optionalString($input, 'code_challenge_method') ?? '';
        if ($responseType !== 'code') {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_response_type_invalid'));
        }
        if ($method !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) !== 1) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_pkce_required'));
        }

        $application = $this->users->requireApplication($clientId);
        if (!in_array($redirectUri, $this->redirectUris($application), true)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_redirect_not_whitelisted'));
        }
        if (IamSql::bool($application['must_pkce']) !== true) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_pkce_forced'));
        }
        try {
            $requestedScopes = ScopePolicy::parse($scope);
            if (!in_array(ScopePolicy::OPENID, $requestedScopes, true)) {
                throw SandIamException::invalidScope(ErrorText::detail('iam_scope_openid_required'));
            }
            ScopePolicy::assertAllowed($requestedScopes, ScopePolicy::applicationScopes($application));
        } catch (SandIamException $error) {
            if ($error->oauthError === 'invalid_scope') {
                throw SandIamException::invalidScope($error->getMessage(), $redirectUri, $state);
            }
            throw $error;
        }

        return [
            'client_id' => $clientId,
            'application' => $application,
            'redirect_uri' => $redirectUri,
            'scope' => ScopePolicy::format($requestedScopes),
            'scopes' => $requestedScopes,
            'challenge' => $challenge,
            'nonce' => $nonce,
            'state' => $state,
        ];
    }

    /**
     * @param array{application:array<string,mixed>,redirect_uri:string,scope:string,challenge:string,nonce:?string,state:?string} $validated
     * @param array<string,mixed> $user
     * @return array{redirect_uri:string,code:string,state:?string}
     */
    private function finishAuthorize(array $validated, array $user, string $authTime): array
    {
        if ($authTime === '') {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_state_stale'));
        }
        $application = $validated['application'];
        $code = 'siam_ac_' . bin2hex(random_bytes(32));
        $this->store->createAuthorizationCode(
            IamSql::int($user['tenant_id']),
            IamSql::int($application['id']),
            IamSql::int($user['id']),
            $this->users->tokenHash($code),
            $validated['redirect_uri'],
            $validated['scope'],
            $validated['challenge'],
            $validated['nonce'],
            $this->config->codeTtlSeconds,
            $authTime,
        );

        $query = ['code' => $code];
        if ($validated['state'] !== null) {
            $query['state'] = $validated['state'];
        }
        $separator = str_contains($validated['redirect_uri'], '?') ? '&' : '?';

        return [
            'redirect_uri' => $validated['redirect_uri'] . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'code' => $code,
            'state' => $validated['state'],
        ];
    }

    /**
     * @param array<string, mixed> $application
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function exchangeCode(array $application, array $input): array
    {
        $code = $this->requiredString($input, 'code');
        $redirectUri = $this->requiredString($input, 'redirect_uri');
        $verifier = $this->requiredString($input, 'code_verifier');
        $row = $this->store->authorizationCodeByHash($this->users->tokenHash($code));
        if ($row === null) {
            throw SandIamException::invalidGrant(ErrorText::detail('iam_code_replayed'));
        }
        if (IamSql::int($row['application_id']) !== IamSql::int($application['id'])
            || IamSql::str($row['redirect_uri']) !== $redirectUri
        ) {
            throw SandIamException::invalidGrant(ErrorText::detail('iam_grant_mismatch'));
        }
        if (IamSql::timeStamp($row['expire_time']) <= time()) {
            throw SandIamException::invalidGrant(ErrorText::detail('iam_code_expired'));
        }
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1
            || !hash_equals(IamSql::str($row['code_challenge']), Rs256Jwt::b64(hash('sha256', $verifier, true)))
        ) {
            throw SandIamException::invalidGrant(ErrorText::detail('iam_pkce_invalid'));
        }
        return $this->store->connection()->transactional(function () use ($application, $code, $row): array {
            $user = $this->store->lockEndUser(IamSql::int($row['user_id']));
            if ($user === null || IamSql::str($user['state']) !== 'active') {
                throw SandIamException::invalidGrant(ErrorText::detail('iam_user_unavailable'));
            }
            if ($this->store->consumeAuthorizationCode($this->users->tokenHash($code)) === null) {
                throw SandIamException::invalidGrant(ErrorText::detail('iam_code_replayed'));
            }
            $scope = ScopePolicy::format(ScopePolicy::parse(IamSql::str($row['scope'])));
            ScopePolicy::assertAllowed(ScopePolicy::parse($scope), ScopePolicy::applicationScopes($application));
            $family = $this->store->createTokenFamily(
                IamSql::int($row['tenant_id']),
                IamSql::int($application['id']),
                IamSql::int($user['id']),
                $scope,
                IamSql::str($row['auth_time']),
            );

            return $this->issueGrant(
                $user,
                $application,
                $family,
                $scope,
                IamSql::timeStamp($row['auth_time']),
                ($row['nonce'] ?? null) === null ? null : IamSql::str($row['nonce']),
                null,
            );
        });
    }

    /**
     * @param array<string, mixed> $application
     * @return array<string, mixed>
     */
    private function refresh(array $application, string $refreshToken): array
    {
        $hash = $this->users->tokenHash($refreshToken);
        /** @var array{tokens:array<string,mixed>|null,replay:bool,invalid:bool} $outcome */
        $outcome = $this->store->connection()->transactional(function () use ($application, $hash): array {
            $row = $this->store->refreshTokenByHash($hash);
            if ($row === null) {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            $family = $this->store->tokenFamilyById(IamSql::int($row['family_id']));
            if ($family === null || IamSql::int($family['application_id']) !== IamSql::int($application['id'])) {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            if (IamSql::str($family['state']) !== 'active') {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            if (IamSql::timeStamp($row['expire_time']) <= time()) {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            if (IamSql::str($row['state']) !== 'active') {
                $this->store->revokeTokenFamily(IamSql::int($family['id']), 'refresh_replay');

                return ['tokens' => null, 'replay' => true, 'invalid' => false];
            }
            $tenant = $this->store->tenantById(IamSql::int($family['tenant_id']));
            if ($tenant === null || IamSql::int($tenant['status']) !== 1) {
                throw SandIamException::forbidden(ErrorText::detail('iam_tenant_unavailable'));
            }
            $familyScopes = ScopePolicy::parse(IamSql::str($family['scope']));
            ScopePolicy::assertAllowed($familyScopes, ScopePolicy::applicationScopes($application));
            $user = $this->store->endUserById(IamSql::int($family['user_id']));
            if ($user === null || IamSql::str($user['state']) !== 'active') {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            if (!$this->store->markRefreshRotated(IamSql::int($row['id']))) {
                $this->store->revokeTokenFamily(IamSql::int($family['id']), 'refresh_replay');

                return ['tokens' => null, 'replay' => true, 'invalid' => false];
            }
            $next = $this->users->mintRefreshToken();
            $this->store->createRefreshToken(
                IamSql::int($family['id']),
                IamSql::int($row['id']),
                $this->users->tokenHash($next),
                IamSql::int($application['refresh_ttl_seconds']),
            );

            return [
                'tokens' => $this->issueGrant($user, $application, $family, IamSql::str($family['scope']), IamSql::timeStamp($family['auth_time']), null, $next),
                'replay' => false,
                'invalid' => false,
            ];
        });
        if ($outcome['replay'] === true) {
            throw SandIamException::invalidGrant(ErrorText::detail('iam_refresh_replay'));
        }
        if ($outcome['invalid'] === true || $outcome['tokens'] === null) {
            throw SandIamException::invalidGrant();
        }

        return $outcome['tokens'];
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $application
     * @param array<string,mixed> $family
     * @return array<string,mixed>
     */
    private function issueGrant(
        array $user,
        array $application,
        array $family,
        string $scope,
        int $authTime,
        ?string $nonce,
        ?string $knownRefreshToken,
    ): array {
        $access = $this->tokens->issue(
            $user,
            $application,
            $family,
            $scope,
            IamSql::int($application['access_ttl_seconds']),
        );
        $refreshToken = $knownRefreshToken;
        if ($refreshToken === null) {
            $refreshToken = $this->users->mintRefreshToken();
            $this->store->createRefreshToken(
                IamSql::int($family['id']),
                null,
                $this->users->tokenHash($refreshToken),
                IamSql::int($application['refresh_ttl_seconds']),
            );
        }

        return [
            'access_token' => $access['access_token'],
            'token_type' => 'Bearer',
            'expires_in' => $access['expires_in'],
            'refresh_token' => $refreshToken,
            'id_token' => $this->tokens->issueId(
                $user,
                $application,
                $authTime,
                IamSql::int($application['access_ttl_seconds']),
                $nonce,
            ),
            'scope' => $scope,
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function authenticatedClient(array $input): array
    {
        $clientId = $this->requiredString($input, 'client_id');
        $application = $this->users->requireApplication($clientId);
        $this->users->assertClientSecret($application, $this->optionalString($input, 'client_secret'));

        return $application;
    }

    /**
     * @param list<string> $requested
     * @param list<string> $granted
     */
    private function scopesCovered(array $requested, array $granted): bool
    {
        foreach ($requested as $scope) {
            if (!in_array($scope, $granted, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $scopes
     */
    private function assertPortalConsent(int $applicationId, int $userId, array $scopes, string $redirectUri, ?string $state): void
    {
        $consent = $this->store->consentByApplicationUser($applicationId, $userId);
        if ($consent !== null && IamSql::str($consent['state']) === 'active'
            && $this->scopesCovered($scopes, ScopePolicy::parse(IamSql::str($consent['scope'])))
        ) {
            return;
        }

        throw new SandIamException(403, 'consent_required', ErrorText::detail('iam_consent_required'), $redirectUri, $state);
    }

    /**
     * @param array<string,mixed> $application
     * @return list<string>
     */
    private function redirectUris(array $application): array
    {
        $decoded = json_decode(IamSql::str($application['redirect_uris']), true);
        if (!is_array($decoded)) {
            throw SandIamException::invalidClient();
        }
        $uris = [];
        foreach ($decoded as $uri) {
            if (is_string($uri)) {
                $uris[] = $uri;
            }
        }

        return $uris;
    }

    /** @param array<string,mixed> $input */
    private function optionalString(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_format_invalid', ['key' => $key]));
        }

        return trim($value);
    }

    /** @param array<string,mixed> $input */
    private function optionalExactString(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_format_invalid', ['key' => $key]));
        }

        return $value;
    }

    /** @param array<string,mixed> $input */
    private function requiredString(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_required', ['key' => $key]));
        }

        return trim($value);
    }
}
