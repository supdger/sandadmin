<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Contract;

use PHPUnit\Framework\Assert;
use Sandadmin\Tests\Support\SandiamFixtureFactory;
use Sandadmin\Tests\Support\WebmanTestServer;

/** SandIAM 契约成功路径：数据落在真库，被测请求全部走真实 webman HTTP 路由。 */
final class SandiamContractFlow
{
    public static function assertSuccess(string $operationId, string $method, string $path): void
    {
        $server = WebmanTestServer::shared();
        match ($operationId) {
            'iamUsersRegister' => self::register($server, $method, $path),
            'iamAuthLogin' => self::login($server, $method, $path),
            'iamUsersMe' => self::me($server, $method, $path),
            'iamUsersUpdateMe' => self::updateMe($server, $method, $path),
            'iamUsersFreezeMe' => self::freezeMe($server, $method, $path),
            'iamAuthPortalLogin' => self::portalLogin($server, $method, $path),
            'iamAuthLogout' => self::logout($server, $method, $path),
            'iamPasswordResetRequest' => self::passwordResetRequest($server, $method, $path),
            'iamPasswordResetConfirm' => self::passwordResetConfirm($server, $method, $path),
            'iamUsersSecurityCenter' => self::securityCenter($server, $method, $path),
            'iamUsersOfflineSession' => self::offlineSession($server, $method, $path),
            'iamUsersRevokeConsent' => self::revokeConsent($server, $method, $path),
            'iamOauthConsentStatus' => self::consentStatus($server, $method, $path),
            'iamOauthConsentApprove' => self::consentApprove($server, $method, $path),
            'iamOauthUserinfo' => self::userinfo($server, $method, $path),
            'iamOauthUserinfoPost' => self::userinfo($server, $method, $path),
            'iamOauthRevoke' => self::revokeToken($server, $method, $path),
            'iamOauthIntrospect' => self::introspectToken($server, $method, $path),
            'iamClientsIndex' => self::clientsIndex($server, $method, $path),
            'iamClientsCreate' => self::clientsCreate($server, $method, $path),
            'iamClientsUpdate' => self::clientsUpdate($server, $method, $path),
            'iamClientsRotateSecret' => self::clientsRotateSecret($server, $method, $path),
            'iamOauthAuthorize' => self::authorize($server, $method, $path),
            'iamOauthToken' => self::token($server, $method, $path),
            'iamJwks' => self::jwks($server, $method, $path),
            'iamOidcDiscovery' => self::discovery($server, $method, $path),
            default => throw new \RuntimeException('未登记的 SandIAM 契约操作：' . $operationId),
        };
    }

    private static function register(WebmanTestServer $server, string $method, string $path): void
    {
        $suffix = bin2hex(random_bytes(5));
        $tenantCode = 'tenant_contract_' . $suffix;
        $loginName = 'contract_user_' . $suffix;
        SandiamFixtureFactory::kernel()->users->createTenant($tenantCode, '契约测试租户');
        $response = $server->request($method, $path, [
            'tenant_code' => $tenantCode,
            'login_name' => $loginName,
            'password' => 'contract-password-' . $suffix,
            'display_name' => '契约测试用户',
            'email' => 'contract@example.test',
        ]);

        Assert::assertSame(201, $response['status'], $response['body']);
        $user = ($response['json'] ?? [])['user'] ?? null;
        Assert::assertIsArray($user);
        Assert::assertSame($loginName, $user['login_name'] ?? null);
        Assert::assertSame('active', $user['state'] ?? null);
    }

    private static function login(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'tenant_code' => $fixture['tenant_code'],
            'client_id' => $fixture['client_id'],
            'login_name' => $fixture['login_name'],
            'password' => $fixture['password'],
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        $json = $response['json'];
        Assert::assertIsArray($json);
        Assert::assertSame('Bearer', $json['token_type'] ?? null);
        Assert::assertNotEmpty($json['access_token'] ?? null);
        Assert::assertNotEmpty($json['refresh_token'] ?? null);
    }

    private static function me(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        $user = ($response['json'] ?? [])['user'] ?? null;
        Assert::assertIsArray($user);
        Assert::assertSame($fixture['login_name'], $user['login_name'] ?? null);
    }

    private static function updateMe(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'display_name' => '契约更新后的名字',
            'email' => 'updated@example.test',
        ], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        $user = ($response['json'] ?? [])['user'] ?? null;
        Assert::assertIsArray($user);
        Assert::assertSame('契约更新后的名字', $user['display_name'] ?? null);
        Assert::assertSame('updated@example.test', $user['email'] ?? null);
    }

    private static function freezeMe(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['frozen'] ?? null);
    }

    private static function authorize(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $grant = self::authorizeGrant($server, $method, $path, $fixture);
        Assert::assertNotEmpty($grant['code']);
    }

    private static function token(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $grant = self::authorizeGrant($server, 'GET', '/api/iam/v1/oauth/authorize', $fixture);
        $response = $server->request($method, $path, [
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $grant['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $grant['verifier'],
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        $json = $response['json'];
        Assert::assertIsArray($json);
        Assert::assertSame('Bearer', $json['token_type'] ?? null);
        Assert::assertSame('openid profile', $json['scope'] ?? null);
        Assert::assertNotEmpty($json['access_token'] ?? null);
        Assert::assertNotEmpty($json['refresh_token'] ?? null);
        Assert::assertNotEmpty($json['id_token'] ?? null);
    }


    private static function portalLogin(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'tenant_code' => $fixture['tenant_code'],
            'login_name' => $fixture['login_name'],
            'password' => $fixture['password'],
        ], null, ['X-Sandiam-Portal: 1']);

        Assert::assertSame(200, $response['status'], $response['body']);
        $user = ($response['json'] ?? [])['user'] ?? null;
        Assert::assertIsArray($user);
        Assert::assertSame($fixture['login_name'], $user['login_name'] ?? null);
        Assert::assertStringContainsString('__Host-sandiam_session=', $response['headers']['set-cookie'] ?? '');
        Assert::assertStringContainsString('HttpOnly', $response['headers']['set-cookie'] ?? '');
    }

    private static function logout(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $cookie = self::portalCookie($server, $fixture);
        $response = $server->request($method, $path, [], null, [
            'Cookie: ' . $cookie,
            'X-Sandiam-Portal: 1',
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['logged_out'] ?? null);
        $denied = $server->request('GET', '/api/iam/v1/users/me/security', [], null, ['Cookie: ' . $cookie]);
        Assert::assertSame(401, $denied['status']);
    }

    private static function passwordResetRequest(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'tenant_code' => $fixture['tenant_code'],
            'login_name' => $fixture['login_name'],
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['accepted'] ?? null);
        Assert::assertArrayNotHasKey('reset_token', $response['json'] ?? []);
    }

    private static function passwordResetConfirm(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $reset = SandiamFixtureFactory::kernel()->users->requestPasswordReset($fixture['tenant_code'], $fixture['login_name']);
        Assert::assertTrue($reset['created']);
        Assert::assertIsString($reset['reset_token']);
        $nextPassword = 'next-password-' . bin2hex(random_bytes(5));
        $response = $server->request($method, $path, [
            'tenant_code' => $fixture['tenant_code'],
            'login_name' => $fixture['login_name'],
            'reset_token' => $reset['reset_token'],
            'password' => $nextPassword,
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['reset'] ?? null);
        $login = SandiamFixtureFactory::kernel()->users->login(
            $fixture['tenant_code'],
            $fixture['client_id'],
            $fixture['login_name'],
            $nextPassword,
        );
        Assert::assertNotEmpty($login['access_token']);
    }

    private static function securityCenter(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $cookie = self::portalCookie($server, $fixture);
        $response = $server->request($method, $path, [], null, ['Cookie: ' . $cookie]);

        Assert::assertSame(200, $response['status'], $response['body']);
        $user = ($response['json'] ?? [])['user'] ?? null;
        Assert::assertIsArray($user);
        Assert::assertSame($fixture['login_name'], $user['login_name'] ?? null);
        Assert::assertNotEmpty(($response['json'] ?? [])['sessions'] ?? null);
    }

    private static function offlineSession(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $cookie = self::portalCookie($server, $fixture);
        $center = $server->request('GET', '/api/iam/v1/users/me/security', [], null, ['Cookie: ' . $cookie]);
        $sessions = ($center['json'] ?? [])['sessions'] ?? null;
        Assert::assertIsArray($sessions);
        $firstSession = $sessions[0] ?? null;
        Assert::assertIsArray($firstSession);
        $sessionId = $firstSession['id'] ?? null;
        Assert::assertIsString($sessionId);
        $path = str_replace('{session_id}', $sessionId, $path);
        $response = $server->request($method, $path, [], null, [
            'Cookie: ' . $cookie,
            'X-Sandiam-Portal: 1',
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['offline'] ?? null);
    }

    private static function revokeConsent(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $cookie = self::portalCookie($server, $fixture);
        $kernel = SandiamFixtureFactory::kernel();
        $authenticated = $kernel->users->authenticateAccessToken($fixture['access_token']);
        $kernel->oauth->approveConsent([
            'client_id' => $fixture['client_id'],
            'scope' => 'openid profile',
            'redirect_uri' => 'https://client.example/callback',
        ], $authenticated['user']);
        $application = $kernel->store->applicationByClientId($fixture['client_id']);
        Assert::assertIsArray($application);
        $consent = $kernel->store->consentByApplicationUser(
            \Sandadmin\Module\SandIam\IamSql::int($application['id']),
            \Sandadmin\Module\SandIam\IamSql::int($authenticated['user']['id']),
        );
        Assert::assertIsArray($consent);
        $path = str_replace('{consent_id}', (string) \Sandadmin\Module\SandIam\IamSql::int($consent['id']), $path);
        $response = $server->request($method, $path, [], null, [
            'Cookie: ' . $cookie,
            'X-Sandiam-Portal: 1',
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['revoked'] ?? null);
    }

    private static function consentStatus(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $cookie = self::portalCookie($server, $fixture);
        $query = http_build_query([
            'client_id' => $fixture['client_id'],
            'scope' => 'openid profile',
            'redirect_uri' => 'https://client.example/callback',
        ]);
        $response = $server->request($method, $path . '?' . $query, [], null, ['Cookie: ' . $cookie]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame($fixture['client_id'], ($response['json'] ?? [])['client_id'] ?? null);
        Assert::assertSame(true, ($response['json'] ?? [])['consent_required'] ?? null);
    }

    private static function consentApprove(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $cookie = self::portalCookie($server, $fixture);
        $response = $server->request($method, $path, [
            'client_id' => $fixture['client_id'],
            'scope' => 'openid profile',
            'redirect_uri' => 'https://client.example/callback',
        ], null, [
            'Cookie: ' . $cookie,
            'X-Sandiam-Portal: 1',
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['approved'] ?? null);
    }

    private static function userinfo(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertNotEmpty(($response['json'] ?? [])['sub'] ?? null);
    }

    private static function revokeToken(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $fixture['refresh_token'],
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        $introspect = SandiamFixtureFactory::kernel()->oauth->introspect([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $fixture['refresh_token'],
        ]);
        Assert::assertSame(false, $introspect['active'] ?? null);
    }

    private static function introspectToken(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $fixture['access_token'],
        ]);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertSame(true, ($response['json'] ?? [])['active'] ?? null);
        Assert::assertSame('access_token', ($response['json'] ?? [])['token_type'] ?? null);
    }

    private static function clientsIndex(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        Assert::assertNotEmpty(($response['json'] ?? [])['clients'] ?? null);
    }

    private static function clientsCreate(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $response = $server->request($method, $path, [
            'tenant_code' => $fixture['tenant_code'],
            'name' => '契约新应用',
            'redirect_uris' => ['https://new-client.example/callback'],
            'public_client' => false,
            'allowed_scopes' => ['openid', 'profile'],
        ], $fixture['access_token']);

        Assert::assertSame(201, $response['status'], $response['body']);
        $client = ($response['json'] ?? [])['client'] ?? null;
        Assert::assertIsArray($client);
        Assert::assertNotEmpty($client['client_id'] ?? null);
        Assert::assertNotEmpty(($response['json'] ?? [])['client_secret'] ?? null);
    }

    private static function clientsUpdate(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $path = str_replace('{client_id}', $fixture['client_id'], $path);
        $response = $server->request($method, $path, [
            'name' => '契约更新应用',
            'redirect_uris' => ['https://client.example/callback', 'https://client.example/second-callback'],
            'allowed_scopes' => ['openid', 'profile', 'email'],
        ], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        $client = ($response['json'] ?? [])['client'] ?? null;
        Assert::assertIsArray($client);
        Assert::assertSame('契约更新应用', $client['name'] ?? null);
    }

    private static function clientsRotateSecret(WebmanTestServer $server, string $method, string $path): void
    {
        $fixture = SandiamFixtureFactory::fixture();
        $path = str_replace('{client_id}', $fixture['client_id'], $path);
        $response = $server->request($method, $path, [], $fixture['access_token']);

        Assert::assertSame(200, $response['status'], $response['body']);
        $secret = ($response['json'] ?? [])['client_secret'] ?? null;
        Assert::assertIsString($secret);
        Assert::assertNotSame($fixture['client_secret'], $secret);
    }

    private static function jwks(WebmanTestServer $server, string $method, string $path): void
    {
        $response = $server->request($method, $path);

        Assert::assertSame(200, $response['status'], $response['body']);
        $keys = ($response['json'] ?? [])['keys'] ?? null;
        Assert::assertIsArray($keys);
        Assert::assertNotEmpty($keys);
        $first = $keys[0] ?? null;
        Assert::assertIsArray($first);
        Assert::assertSame('RSA', $first['kty'] ?? null);
    }

    private static function discovery(WebmanTestServer $server, string $method, string $path): void
    {
        $response = $server->request($method, $path);

        Assert::assertSame(200, $response['status'], $response['body']);
        $json = $response['json'];
        Assert::assertIsArray($json);
        Assert::assertSame('https://iam.example.test', $json['issuer'] ?? null);
        Assert::assertSame('https://iam.example.test/api/iam/v1/oauth/token', $json['token_endpoint'] ?? null);
        Assert::assertSame('https://iam.example.test/.well-known/jwks.json', $json['jwks_uri'] ?? null);
    }


    /**
     * @param array{tenant_code:string,client_id:string,client_secret:string,login_name:string,password:string,access_token:string,refresh_token:string} $fixture
     */
    private static function portalCookie(WebmanTestServer $server, array $fixture): string
    {
        $response = $server->request('POST', '/api/iam/v1/auth/portal-login', [
            'tenant_code' => $fixture['tenant_code'],
            'login_name' => $fixture['login_name'],
            'password' => $fixture['password'],
        ], null, ['X-Sandiam-Portal: 1']);
        Assert::assertSame(200, $response['status'], $response['body']);
        $header = $response['headers']['set-cookie'] ?? '';
        $cookie = explode(';', $header, 2)[0];
        Assert::assertStringStartsWith('__Host-sandiam_session=', $cookie);

        return $cookie;
    }

    /**
     * @param array{tenant_code:string,client_id:string,client_secret:string,login_name:string,password:string,access_token:string,refresh_token:string} $fixture
     * @return array{code:string,verifier:string}
     */
    private static function authorizeGrant(WebmanTestServer $server, string $method, string $path, array $fixture): array
    {
        $pkce = SandiamFixtureFactory::pkce();
        $query = http_build_query([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'state' => 'contract-state',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ]);
        $response = $server->request($method, $path . '?' . $query, [], $fixture['access_token']);

        Assert::assertSame(302, $response['status'], $response['body']);
        $location = $response['headers']['location'] ?? '';
        Assert::assertNotSame('', $location);
        Assert::assertStringStartsWith('https://client.example/callback?', $location);
        $rawQuery = parse_url($location, PHP_URL_QUERY);
        Assert::assertIsString($rawQuery);
        $values = [];
        parse_str($rawQuery, $values);
        Assert::assertSame('contract-state', $values['state'] ?? null);
        $code = $values['code'] ?? null;
        Assert::assertIsString($code);
        Assert::assertNotSame('', $code);

        return ['code' => $code, 'verifier' => $pkce['verifier']];
    }
}
