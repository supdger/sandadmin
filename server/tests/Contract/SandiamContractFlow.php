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
        $queryString = parse_url($location, PHP_URL_QUERY);
        Assert::assertIsString($queryString);
        $values = [];
        parse_str($queryString, $values);
        Assert::assertSame('contract-state', $values['state'] ?? null);
        $code = $values['code'] ?? null;
        Assert::assertIsString($code);
        Assert::assertNotSame('', $code);

        return ['code' => $code, 'verifier' => $pkce['verifier']];
    }
}
