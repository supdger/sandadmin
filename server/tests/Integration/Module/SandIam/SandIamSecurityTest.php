<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\SandIam;

use Sandadmin\Http\DevPrincipal;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\SandIam\IamSql;
use Sandadmin\Module\SandIam\SandIamConfig;
use Sandadmin\Module\SandIam\SandIamController;
use Sandadmin\Module\SandIam\SandIamException;
use Sandadmin\Module\SandIam\SandIamKernel;
use support\Request;

/** SandIAM 协议与两套身份体系隔离边界的真库回归。 */
final class SandIamSecurityTest extends SandIamCase
{
    protected function tearDown(): void
    {
        putenv('SAND_DEV_LOGIN');
    }

    public function testRegistrationLoginProfileAndFreezeLifecycle(): void
    {
        $fixture = self::fixture();
        $authenticated = self::$kernel->users->authenticateAccessToken($fixture['access_token']);
        self::assertSame($fixture['login_name'], IamSql::str($authenticated['user']['login_name']));
        self::assertSame('sandiam', $authenticated['claims']['aud'] ?? null);
        self::assertSame('iam_access', $authenticated['claims']['typ'] ?? null);

        $profile = self::$kernel->users->updateProfile($fixture['access_token'], [
            'display_name' => '新的显示名',
            'email' => 'user@example.test',
        ]);
        self::assertSame('新的显示名', $profile['display_name'] ?? null);
        self::assertSame('user@example.test', $profile['email'] ?? null);

        self::$kernel->users->freeze(IamSql::int($authenticated['user']['id']), '测试冻结');
        self::expectException(SandIamException::class);
        self::$kernel->users->authenticateAccessToken($fixture['access_token']);
    }

    public function testAuthorizationCodeIsSingleUseAndPkceIsEnforced(): void
    {
        $fixture = self::fixture();
        $pkce = self::pkce();
        $grant = self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'state' => 'state-one',
            'nonce' => 'nonce-one',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $fixture['access_token']);
        self::assertStringContainsString('code=', $grant['redirect_uri']);
        self::assertStringContainsString('state=state-one', $grant['redirect_uri']);

        $token = self::$kernel->oauth->token([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $grant['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $pkce['verifier'],
        ]);
        self::assertArrayHasKey('access_token', $token);
        self::assertArrayHasKey('refresh_token', $token);
        self::assertArrayHasKey('id_token', $token);
        $idPayload = self::jwtPayload(IamSql::str($token['id_token']));
        self::assertSame('nonce-one', $idPayload['nonce'] ?? null);

        $refreshed = self::$kernel->oauth->token([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'grant_type' => 'refresh_token',
            'refresh_token' => IamSql::str($token['refresh_token']),
        ]);
        self::assertSame('openid profile', $refreshed['scope'] ?? null);
        $refreshedIdPayload = self::jwtPayload(IamSql::str($refreshed['id_token']));
        self::assertSame($idPayload['auth_time'] ?? null, $refreshedIdPayload['auth_time'] ?? null);

        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'authorization_code',
                'code' => $grant['code'],
                'redirect_uri' => 'https://client.example/callback',
                'code_verifier' => $pkce['verifier'],
            ]);
            self::fail('授权码二次重放必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }

        $secondPkce = self::pkce();
        $second = self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $secondPkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $fixture['access_token']);
        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'authorization_code',
                'code' => $second['code'],
                'redirect_uri' => 'https://client.example/callback',
                'code_verifier' => 'wrong-verifier-wrong-verifier-wrong-verifier-wrong',
            ]);
            self::fail('错误 PKCE verifier 必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }
        $corrected = self::$kernel->oauth->token([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $second['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $secondPkce['verifier'],
        ]);
        self::assertArrayHasKey('access_token', $corrected, '错误 verifier 不得提前烧掉授权码');
    }

    public function testRefreshRotationAndReplayRevokeWholeTokenFamily(): void
    {
        $fixture = self::fixture();
        $rotated = self::$kernel->oauth->token([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'grant_type' => 'refresh_token',
            'refresh_token' => $fixture['refresh_token'],
        ]);
        self::assertNotSame($fixture['refresh_token'], $rotated['refresh_token']);

        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'refresh_token',
                'refresh_token' => $fixture['refresh_token'],
            ]);
            self::fail('Refresh Token 重放必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }

        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'refresh_token',
                'refresh_token' => $rotated['refresh_token'],
            ]);
            self::fail('重放之后整条令牌家族必须吊销');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }

        try {
            self::$kernel->users->authenticateAccessToken(IamSql::str($rotated['access_token']));
            self::fail('令牌家族吊销后未过期 Access Token 必须同时失效');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }
    }

    public function testCompetingActiveSigningKeysStillVerifyIssuedTokens(): void
    {
        $fixture = self::fixture();
        self::$kernel->users->authenticateAccessToken($fixture['access_token']);
        self::createCompetingSigningKey();

        $authenticated = self::$kernel->users->authenticateAccessToken($fixture['access_token']);
        self::assertSame($fixture['login_name'], IamSql::str($authenticated['user']['login_name']));
    }

    public function testJwksStaysAvailableWhenPrivateKeyCannotUnwrap(): void
    {
        self::$kernel->signingKeys->activeMaterial();
        $wrongKeys = EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('x', 32)), '');
        $brokenKernel = SandIamKernel::fromConnection(
            self::$conn,
            $wrongKeys,
            new SandIamConfig('https://iam.example.test', 'sandiam'),
        );

        $jwks = $brokenKernel->signingKeys->jwks();
        self::assertNotEmpty($jwks['keys']);
        self::assertArrayNotHasKey('pem', $jwks['keys'][0]);
    }

    public function testRedirectUriOutsideExactWhitelistIsRejected(): void
    {
        $fixture = self::fixture();
        $pkce = self::pkce();
        $this->expectException(SandIamException::class);
        self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/evil-callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $fixture['access_token']);
    }

    public function testPlatformAndSandIamTokensAreRejectedAcrossBoundary(): void
    {
        $fixture = self::fixture();
        putenv('SAND_DEV_LOGIN=1');
        $platformToken = bin2hex(random_bytes(32));
        $principal = new DevPrincipal(self::$conn);

        $platformActor = $principal->resolve(self::adminRequest($platformToken));
        self::assertNotNull($platformActor, '开发平台令牌应能进入平台后台开发身份链');
        self::$conn->insert('sand_system_session', [
            'user_id' => $platformActor->userId,
            'token_hash' => hash('sha256', $platformToken),
            'auth_method' => 'dev',
            'ip' => '127.0.0.1',
            'expire_time' => '2030-01-01 00:00:00',
        ]);
        self::assertSame(
            1,
            IamSql::int(self::$conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_session WHERE token_hash = :hash',
                ['hash' => hash('sha256', $platformToken)],
            )),
            '平台后台会话令牌必须真实落在 sand_system_session',
        );
        self::assertNull($principal->resolve(self::adminRequest($fixture['access_token'])), 'SandIAM 令牌不得进入平台后台身份链');

        try {
            self::$kernel->users->authenticateAccessToken($platformToken);
            self::fail('平台后台令牌不得通过 SandIAM 验证');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }

        $controller = new SandIamController(self::$kernel);
        $allowed = $controller->me(self::iamRequest('/api/iam/v1/users/me', $fixture['access_token']));
        self::assertSame(200, $allowed->getStatusCode());
        $denied = $controller->me(self::iamRequest('/api/iam/v1/users/me', $platformToken));
        self::assertSame(401, $denied->getStatusCode());

        $jwks = $controller->jwks(self::iamRequest('/.well-known/jwks.json', null));
        self::assertSame(200, $jwks->getStatusCode());
        self::assertStringContainsString('"keys"', $jwks->rawBody());
        $discovery = $controller->discovery(self::iamRequest('/.well-known/openid-configuration', null));
        self::assertSame(200, $discovery->getStatusCode());
        $metadata = json_decode($discovery->rawBody(), true);
        self::assertIsArray($metadata);
        self::assertSame('https://iam.example.test', $metadata['issuer'] ?? null);
    }

    /** @return array<string,mixed> */
    private static function jwtPayload(string $token): array
    {
        $parts = explode('.', $token);
        self::assertCount(3, $parts);
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        self::assertIsString($raw);
        $payload = json_decode($raw, true);
        self::assertIsArray($payload);
        $claims = [];
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $claims[$key] = $value;
            }
        }

        return $claims;
    }

    private static function createCompetingSigningKey(): void
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        if ($resource === false) {
            throw new \RuntimeException('测试签名私钥生成失败');
        }
        $privatePem = '';
        if (!openssl_pkey_export($resource, $privatePem) || !is_string($privatePem) || $privatePem === '') {
            throw new \RuntimeException('测试签名私钥导出失败');
        }
        $details = openssl_pkey_get_details($resource);
        if (!is_array($details) || !isset($details['rsa'], $details['key']) || !is_array($details['rsa'])) {
            throw new \RuntimeException('测试签名公钥读取失败');
        }
        $kid = 'siam_key_test_' . bin2hex(random_bytes(8));
        $publicJwk = [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => \Sandadmin\Module\SandIam\Rs256Jwt::b64(IamSql::str($details['rsa']['n'] ?? null)),
            'e' => \Sandadmin\Module\SandIam\Rs256Jwt::b64(IamSql::str($details['rsa']['e'] ?? null)),
            'pem' => IamSql::str($details['key']),
        ];
        $json = json_encode($publicJwk, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('测试签名公钥编码失败');
        }
        self::$kernel->store->createSigningKey($kid, $json, self::$keys->wrapKey($privatePem, 'sandiam-signing'));
    }

    private static function adminRequest(string $token): Request
    {
        $buffer = "GET /api/admin/v1/me HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer {$token}\r\n\r\n";

        return new class($buffer) extends Request {
            public function getRemoteIp(): string
            {
                return '127.0.0.1';
            }
        };
    }

    private static function iamRequest(string $path, ?string $token): Request
    {
        $authorization = $token === null ? '' : "Authorization: Bearer {$token}\r\n";

        return new Request("GET {$path} HTTP/1.1\r\nHost: iam.example.test\r\n{$authorization}\r\n");
    }
}
