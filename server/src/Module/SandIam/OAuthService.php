<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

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
     * @param array<string, mixed> $input
     * @return array{redirect_uri:string,code:string,state:?string}
     */
    public function authorize(array $input, string $accessToken): array
    {
        $clientId = $this->requiredString($input, 'client_id');
        $redirectUri = $this->requiredString($input, 'redirect_uri');
        $responseType = $this->requiredString($input, 'response_type');
        $scope = $this->optionalString($input, 'scope') ?? 'openid profile';
        $state = $this->optionalString($input, 'state');
        $challenge = $this->requiredString($input, 'code_challenge');
        $method = $this->optionalString($input, 'code_challenge_method') ?? '';
        if ($responseType !== 'code') {
            throw SandIamException::invalidRequest('只支持授权码模式');
        }
        if (!in_array('openid', preg_split('/\s+/', $scope) ?: [], true)) {
            throw SandIamException::invalidRequest('scope 必须包含 openid');
        }
        if ($method !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) !== 1) {
            throw SandIamException::invalidRequest('必须使用 S256 PKCE');
        }

        $application = $this->users->requireApplication($clientId);
        if (!in_array($redirectUri, $this->redirectUris($application), true)) {
            throw SandIamException::invalidRequest('回调地址不在白名单内');
        }
        if (IamSql::bool($application['must_pkce']) !== true) {
            throw SandIamException::invalidRequest('第一阶段客户端必须强制 PKCE');
        }

        $authenticated = $this->users->authenticateAccessToken($accessToken);
        $claims = $authenticated['claims'];
        if (($claims['client_id'] ?? null) !== $clientId) {
            throw SandIamException::forbidden('当前用户凭证不属于这个客户端');
        }
        $user = $authenticated['user'];
        $code = 'siam_ac_' . bin2hex(random_bytes(32));
        $this->store->createAuthorizationCode(
            IamSql::int($user['tenant_id']),
            IamSql::int($application['id']),
            IamSql::int($user['id']),
            $this->users->tokenHash($code),
            $redirectUri,
            $scope,
            $challenge,
            $this->config->codeTtlSeconds,
        );

        $query = ['code' => $code];
        if ($state !== null) {
            $query['state'] = $state;
        }
        $separator = str_contains($redirectUri, '?') ? '&' : '?';

        return [
            'redirect_uri' => $redirectUri . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'code' => $code,
            'state' => $state,
        ];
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
            default => throw SandIamException::invalidRequest('不支持的授权类型'),
        };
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
        $row = $this->store->consumeAuthorizationCode($this->users->tokenHash($code));
        if ($row === null) {
            throw SandIamException::invalidGrant('授权码已被使用或不存在');
        }
        if (IamSql::int($row['application_id']) !== IamSql::int($application['id'])
            || IamSql::str($row['redirect_uri']) !== $redirectUri
        ) {
            throw SandIamException::invalidGrant('授权码与客户端或回调地址不匹配');
        }
        if (IamSql::timeStamp($row['expire_time']) <= time()) {
            throw SandIamException::invalidGrant('授权码已过期');
        }
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1
            || !hash_equals(IamSql::str($row['code_challenge']), Rs256Jwt::b64(hash('sha256', $verifier, true)))
        ) {
            throw SandIamException::invalidGrant('PKCE 校验失败');
        }
        $user = $this->store->endUserById(IamSql::int($row['user_id']));
        if ($user === null || IamSql::str($user['state']) !== 'active') {
            throw SandIamException::invalidGrant('产品用户不可用');
        }
        $family = $this->store->createTokenFamily(
            IamSql::int($row['tenant_id']),
            IamSql::int($application['id']),
            IamSql::int($user['id']),
        );

        return $this->issueGrant($user, $application, $family, IamSql::str($row['scope']), IamSql::timeStamp($row['auth_time']), null, null);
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
            if (IamSql::str($row['state']) !== 'active' || !$this->store->markRefreshRotated(IamSql::int($row['id']))) {
                $this->store->revokeTokenFamily(IamSql::int($family['id']), 'refresh_replay');

                return ['tokens' => null, 'replay' => true, 'invalid' => false];
            }
            if (IamSql::timeStamp($row['expire_time']) <= time()) {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            $user = $this->store->endUserById(IamSql::int($family['user_id']));
            if ($user === null || IamSql::str($user['state']) !== 'active') {
                return ['tokens' => null, 'replay' => false, 'invalid' => true];
            }
            $next = $this->users->mintRefreshToken();
            $this->store->createRefreshToken(
                IamSql::int($family['id']),
                IamSql::int($row['id']),
                $this->users->tokenHash($next),
                IamSql::int($application['refresh_ttl_seconds']),
            );

            return [
                'tokens' => $this->issueGrant($user, $application, $family, 'openid profile iam:user', IamSql::timeStamp($family['auth_time']), null, $next),
                'replay' => false,
                'invalid' => false,
            ];
        });
        if ($outcome['replay'] === true) {
            throw SandIamException::invalidGrant('Refresh Token 重放，令牌家族已吊销');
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
            $scope . ' iam:user',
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
            throw SandIamException::invalidRequest('参数格式不正确 ' . $key);
        }

        return trim($value);
    }

    /** @param array<string,mixed> $input */
    private function requiredString(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw SandIamException::invalidRequest('缺少必要参数 ' . $key);
        }

        return trim($value);
    }
}
