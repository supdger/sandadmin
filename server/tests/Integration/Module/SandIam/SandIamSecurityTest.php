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
use Sandadmin\Module\SandIam\ScopePolicy;
use Sandadmin\Tests\Support\WebmanTestServer;
use support\Request;

/** SandIAM 协议与两套身份体系隔离边界的真库回归。 */
final class SandIamSecurityTest extends SandIamCase
{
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

    public function testSigningKeyRotationKeepsOldTokensAndPublishesBothKeys(): void
    {
        $fixture = self::fixture();
        $before = self::$kernel->signingKeys->activeMaterial();
        $rotated = self::$kernel->signingKeys->rotate();
        self::assertNotSame($before['kid'], $rotated['kid']);

        $authenticated = self::$kernel->users->authenticateAccessToken($fixture['access_token']);
        self::assertSame($fixture['login_name'], IamSql::str($authenticated['user']['login_name']));
        $jwks = self::$kernel->signingKeys->jwks();
        $kids = array_map(static fn (array $jwk): string => IamSql::str($jwk['kid'] ?? null), $jwks['keys']);
        self::assertContains($before['kid'], $kids);
        self::assertContains($rotated['kid'], $kids);

        $login = self::$kernel->users->login(
            $fixture['tenant_code'],
            $fixture['client_id'],
            $fixture['login_name'],
            $fixture['password'],
        );
        self::assertSame($rotated['kid'], self::jwtHeader(IamSql::str($login['access_token']))['kid'] ?? null);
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
        $server = WebmanTestServer::shared();
        $login = $server->request('POST', '/api/admin/v1/auth/dev-login', [], null, ['X-Requested-With: XMLHttpRequest']);
        self::assertSame(200, $login['status'], '开发本机登录必须签出真实落库的平台会话');
        $loginPayload = ($login['json'] ?? [])['data'] ?? null;
        self::assertIsArray($loginPayload);
        $platformToken = $loginPayload['access_token'] ?? null;
        self::assertIsString($platformToken);
        self::assertSame(
            1,
            IamSql::int(self::$conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_session WHERE token_hash = :hash',
                ['hash' => hash('sha256', $platformToken)],
            )),
            '平台后台会话令牌必须真实落在 sand_system_session',
        );

        $platformAllowed = $server->request('GET', '/api/admin/v1/me', [], $platformToken);
        self::assertSame(200, $platformAllowed['status'], '真实平台后台会话应能通过后台真实路由');
        $forgedToken = bin2hex(random_bytes(32));
        $forgedDenied = $server->request('GET', '/api/admin/v1/me', [], $forgedToken);
        self::assertSame(401, $forgedDenied['status'], '伪造平台令牌不得进入后台真实路由');
        $crossDenied = $server->request('GET', '/api/admin/v1/me', [], $fixture['access_token']);
        self::assertSame(401, $crossDenied['status'], 'SandIAM 令牌不得进入平台后台真实路由');

        try {
            self::$kernel->users->authenticateAccessToken($platformToken);
            self::fail('平台后台令牌不得通过 SandIAM 验证');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }

        $iamAllowed = $server->request('GET', '/api/iam/v1/users/me', [], $fixture['access_token']);
        self::assertSame(200, $iamAllowed['status']);
        $iamDenied = $server->request('GET', '/api/iam/v1/users/me', [], $platformToken);
        self::assertSame(401, $iamDenied['status']);

        $jwks = $server->request('GET', '/.well-known/jwks.json');
        self::assertSame(200, $jwks['status']);
        self::assertStringContainsString('"keys"', $jwks['body']);
        $discovery = $server->request('GET', '/.well-known/openid-configuration');
        self::assertSame(200, $discovery['status']);
        $metadata = $discovery['json'];
        self::assertIsArray($metadata);
        self::assertSame('https://iam.example.test', $metadata['issuer'] ?? null);
    }

    public function testDisabledPlatformAdminCannotReceiveDevSession(): void
    {
        $principal = new DevPrincipal(self::$conn);
        $issued = $principal->issue('127.0.0.1', 'scope-test');
        $adminId = IamSql::int($issued['user']['id']);
        $sessionCount = IamSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_session WHERE user_id = :user',
            ['user' => $adminId],
        ));
        $status = IamSql::int(self::$conn->fetchOne(
            'SELECT status FROM sand_system_user WHERE id = :id',
            ['id' => $adminId],
        ));

        self::$conn->update('sand_system_user', ['status' => 2], ['id' => $adminId]);
        try {
            try {
                $principal->issue('127.0.0.1', 'scope-test');
                self::fail('平台 admin 停用后不得签发开发会话');
            } catch (\RuntimeException $error) {
                self::assertSame('开发账号不可用', $error->getMessage());
            }
            self::assertSame($sessionCount, IamSql::int(self::$conn->fetchOne(
                'SELECT COUNT(*) FROM sand_system_session WHERE user_id = :user',
                ['user' => $adminId],
            )), '停用 admin 不得留下看似成功但不可用的会话');
        } finally {
            self::$conn->update('sand_system_user', ['status' => $status], ['id' => $adminId]);
        }
    }

    public function testScopeWhitelistAndClientGrantAreEnforced(): void
    {
        $fixture = self::fixture();
        $pkce = self::pkce();
        try {
            self::$kernel->oauth->authorize([
                'client_id' => $fixture['client_id'],
                'redirect_uri' => 'https://client.example/callback',
                'response_type' => 'code',
                'scope' => 'openid not-a-real-scope',
                'code_challenge' => $pkce['challenge'],
                'code_challenge_method' => 'S256',
            ], $fixture['access_token']);
            self::fail('不在白名单内的 scope 必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_scope', $error->oauthError);
        }

        $application = self::$kernel->store->applicationByClientId($fixture['client_id']);
        self::assertNotNull($application);
        $allowedJson = json_encode(ScopePolicy::OIDC_SCOPES, JSON_UNESCAPED_SLASHES);
        self::assertIsString($allowedJson);
        self::$conn->update('iam_application', ['allowed_scopes' => $allowedJson], ['id' => IamSql::int($application['id'])]);
        $limitedLogin = self::$kernel->users->login(
            $fixture['tenant_code'],
            $fixture['client_id'],
            $fixture['login_name'],
            $fixture['password'],
        );
        self::assertSame('openid profile email phone', self::jwtPayload(IamSql::str($limitedLogin['access_token']))['scope'] ?? null);

        $writePkce = self::pkce();
        try {
            self::$kernel->oauth->authorize([
                'client_id' => $fixture['client_id'],
                'redirect_uri' => 'https://client.example/callback',
                'response_type' => 'code',
                'scope' => 'openid ' . ScopePolicy::USER_WRITE,
                'state' => 'scope-state',
                'code_challenge' => $writePkce['challenge'],
                'code_challenge_method' => 'S256',
            ], IamSql::str($limitedLogin['access_token']));
            self::fail('客户端未授权的写 scope 必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_scope', $error->oauthError);
            self::assertSame('https://client.example/callback', $error->redirectUri);
            self::assertSame('scope-state', $error->state);
        }

        $controller = new SandIamController(self::$kernel);
        $query = http_build_query([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid ' . ScopePolicy::USER_WRITE,
            'state' => 'scope-state',
            'code_challenge' => $writePkce['challenge'],
            'code_challenge_method' => 'S256',
        ]);
        $denied = $controller->authorize(self::iamRequest(
            '/api/iam/v1/oauth/authorize?' . $query,
            IamSql::str($limitedLogin['access_token']),
        ));
        self::assertSame(302, $denied->getStatusCode());
        $location = $denied->getHeader('Location');
        self::assertIsString($location);
        self::assertStringContainsString('error=invalid_scope', $location);
        self::assertStringContainsString('state=scope-state', $location);

        $oidcPkce = self::pkce();
        $grant = self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $oidcPkce['challenge'],
            'code_challenge_method' => 'S256',
        ], IamSql::str($limitedLogin['access_token']));
        self::assertStringContainsString('code=', $grant['redirect_uri']);
    }

    public function testOpenidOnlyTokenCannotReadProfileWriteProfileOrFreeze(): void
    {
        $fixture = self::fixture();
        $openidToken = self::grantAccessToken($fixture, 'openid');
        $accessToken = IamSql::str($openidToken['access_token']);
        $authenticated = self::$kernel->users->authenticateAccessToken($accessToken);
        self::assertSame('openid', $authenticated['claims']['scope'] ?? null);

        $controller = new SandIamController(self::$kernel);
        self::assertSame(403, $controller->me(self::iamRequest('/api/iam/v1/users/me', $accessToken))->getStatusCode());
        self::assertSame(403, $controller->updateMe(self::iamJsonRequest('PUT', '/api/iam/v1/users/me', $accessToken, [
            'display_name' => '越权改名',
        ]))->getStatusCode());
        self::assertSame(403, $controller->freezeMe(self::iamJsonRequest('POST', '/api/iam/v1/users/me/freeze', $accessToken, []))->getStatusCode());

        try {
            self::$kernel->users->updateProfile($accessToken, ['display_name' => '越权改名']);
            self::fail('只有 openid 的令牌不得修改资料');
        } catch (SandIamException $error) {
            self::assertSame('insufficient_scope', $error->oauthError);
            self::assertSame(403, $error->status);
        }

        $writeToken = self::grantAccessToken($fixture, 'openid profile ' . ScopePolicy::USER_WRITE);
        $writeAccessToken = IamSql::str($writeToken['access_token']);
        self::assertSame(200, $controller->me(self::iamRequest('/api/iam/v1/users/me', $writeAccessToken))->getStatusCode());
        $updateResponse = $controller->updateMe(self::iamJsonRequest('PUT', '/api/iam/v1/users/me', $writeAccessToken, [
            'display_name' => '授权改名',
        ]));
        self::assertSame(200, $updateResponse->getStatusCode());
    }

    public function testOpenidOnlyBearerCannotAuthorizeBroaderScopes(): void
    {
        $fixture = self::fixture();
        $openidToken = self::grantAccessToken($fixture, 'openid');
        $pkce = self::pkce();

        try {
            self::$kernel->oauth->authorize([
                'client_id' => $fixture['client_id'],
                'redirect_uri' => 'https://client.example/callback',
                'response_type' => 'code',
                'scope' => 'openid ' . ScopePolicy::USER_WRITE,
                'state' => 'bearer-scope-state',
                'code_challenge' => $pkce['challenge'],
                'code_challenge_method' => 'S256',
            ], IamSql::str($openidToken['access_token']));
            self::fail('只有 openid 的 bearer 不得授权写 scope');
        } catch (SandIamException $error) {
            self::assertSame('invalid_scope', $error->oauthError);
            self::assertSame('https://client.example/callback', $error->redirectUri);
            self::assertSame('bearer-scope-state', $error->state);
        }
    }

    public function testScopeErrorCallbackPreservesExactState(): void
    {
        $fixture = self::fixture();
        $pkce = self::pkce();
        $exactState = ' padded state ';

        try {
            self::$kernel->oauth->authorize([
                'client_id' => $fixture['client_id'],
                'redirect_uri' => 'https://client.example/callback',
                'response_type' => 'code',
                'scope' => 'openid not-a-real-scope',
                'state' => $exactState,
                'code_challenge' => $pkce['challenge'],
                'code_challenge_method' => 'S256',
            ], $fixture['access_token']);
            self::fail('非法 scope 必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_scope', $error->oauthError);
            self::assertSame($exactState, $error->state);
        }
    }

    public function testLoginResponseRedactsContactFieldsOutsideClientScopes(): void
    {
        $fixture = self::fixture();
        $authenticated = self::$kernel->users->authenticateAccessToken($fixture['access_token']);
        self::$conn->update('iam_end_user', [
            'email' => 'scoped@example.test',
            'phone' => '13900001111',
        ], ['id' => IamSql::int($authenticated['user']['id'])]);

        $fullLogin = self::$kernel->users->login(
            $fixture['tenant_code'],
            $fixture['client_id'],
            $fixture['login_name'],
            $fixture['password'],
        );
        self::assertSame('scoped@example.test', ($fullLogin['user']['email'] ?? null));
        self::assertSame('13900001111', ($fullLogin['user']['phone'] ?? null));

        $application = self::$kernel->store->applicationByClientId($fixture['client_id']);
        self::assertNotNull($application);
        $allowedJson = json_encode([ScopePolicy::OPENID, ScopePolicy::PROFILE], JSON_UNESCAPED_SLASHES);
        self::assertIsString($allowedJson);
        self::$conn->update('iam_application', ['allowed_scopes' => $allowedJson], ['id' => IamSql::int($application['id'])]);
        $limitedLogin = self::$kernel->users->login(
            $fixture['tenant_code'],
            $fixture['client_id'],
            $fixture['login_name'],
            $fixture['password'],
        );

        self::assertSame('openid profile', self::jwtPayload(IamSql::str($limitedLogin['access_token']))['scope'] ?? null);
        self::assertNull($limitedLogin['user']['email'] ?? null);
        self::assertNull($limitedLogin['user']['phone'] ?? null);
    }

    public function testDisabledTenantRejectsAccessTokenAndRefreshToken(): void
    {
        $fixture = self::fixture();
        self::$conn->update('iam_tenant', ['status' => 2], ['code' => $fixture['tenant_code']]);

        try {
            self::$kernel->users->authenticateAccessToken($fixture['access_token']);
            self::fail('租户停用后 Access Token 必须立即失效');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
            self::assertSame(401, $error->status);
        }

        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'refresh_token',
                'refresh_token' => $fixture['refresh_token'],
            ]);
            self::fail('租户停用后 Refresh Token 不得续签');
        } catch (SandIamException $error) {
            self::assertContains($error->status, [401, 403]);
        }
    }

    public function testAuthorizationDoesNotRewriteOriginalAuthenticationTime(): void
    {
        $fixture = self::fixture();
        $accessPayload = self::jwtPayload($fixture['access_token']);
        $familyId = IamSql::int($accessPayload['family_id'] ?? null);
        self::assertGreaterThan(0, $familyId);
        $originalAuthTime = '2020-01-02 03:04:05';
        self::$conn->update('iam_token_family', ['auth_time' => $originalAuthTime], ['id' => $familyId]);

        $token = self::grantAccessToken($fixture, 'openid profile');
        $idPayload = self::jwtPayload(IamSql::str($token['id_token']));
        self::assertSame(IamSql::timeStamp($originalAuthTime), IamSql::int($idPayload['auth_time'] ?? null));
    }

    public function testLoginFailureRunsEqualCostPasswordVerificationAndKeepsUniformError(): void
    {
        $fixture = self::fixture();

        $missingStarted = hrtime(true);
        try {
            self::$kernel->users->login($fixture['tenant_code'], $fixture['client_id'], 'missing_' . $fixture['login_name'], 'wrong-password');
            self::fail('不存在账号不得登录');
        } catch (SandIamException $missingError) {
            $missingElapsed = (hrtime(true) - $missingStarted) / 1_000_000;
        }

        $wrongStarted = hrtime(true);
        try {
            self::$kernel->users->login($fixture['tenant_code'], $fixture['client_id'], $fixture['login_name'], 'wrong-password');
            self::fail('错误密码不得登录');
        } catch (SandIamException $wrongError) {
            $wrongElapsed = (hrtime(true) - $wrongStarted) / 1_000_000;
        }

        self::assertSame($missingError->getMessage(), $wrongError->getMessage());
        self::assertSame($missingError->oauthError, $wrongError->oauthError);
        self::assertSame($missingError->status, $wrongError->status);
        self::assertGreaterThan(20.0, $missingElapsed, '不存在账号也必须完成等开销 Argon2id 校验');
        self::assertGreaterThan(20.0, $wrongElapsed);
        self::assertLessThan($wrongElapsed * 3.0, $missingElapsed, '账号存在与否不得产生数量级时序差异');

        $authenticated = self::$kernel->users->authenticateAccessToken($fixture['access_token']);
        self::$kernel->users->freeze(IamSql::int($authenticated['user']['id']), '测试冻结');
        $frozenStarted = hrtime(true);
        try {
            self::$kernel->users->login($fixture['tenant_code'], $fixture['client_id'], $fixture['login_name'], $fixture['password']);
            self::fail('停用账号不得登录');
        } catch (SandIamException $frozenError) {
            $frozenElapsed = (hrtime(true) - $frozenStarted) / 1_000_000;
        }
        self::assertSame($wrongError->getMessage(), $frozenError->getMessage());
        self::assertGreaterThan(20.0, $frozenElapsed, '停用账号也必须完成等开销 Argon2id 校验');
    }


    public function testConcurrentAuthorizationCodeReplayAcrossTwoConnectionsAllowsOneExchange(): void
    {
        $fixture = self::fixture();
        $pkce = self::pkce();
        $grant = self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $fixture['access_token']);
        $dbUrl = getenv('SAND_TEST_DB_URL');
        self::assertIsString($dbUrl);
        $worker = dirname(__DIR__, 3) . '/Support/sandiam-code-exchange-worker.php';
        self::assertFileExists($worker);
        $startAt = (string) (microtime(true) + 0.8);
        $processes = [];
        $pipeSets = [];
        $resultFiles = [];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        for ($index = 0; $index < 2; $index++) {
            $resultFile = sys_get_temp_dir() . '/sandiam-code-replay-' . bin2hex(random_bytes(8)) . '-' . $index;
            $resultFiles[] = $resultFile;
            $pipes = [];
            $process = proc_open([
                PHP_BINARY,
                $worker,
                $dbUrl,
                $fixture['client_id'],
                $fixture['client_secret'],
                IamSql::str($grant['code']),
                'https://client.example/callback',
                $pkce['verifier'],
                $startAt,
                $resultFile,
            ], $descriptors, $pipes);
            if ($process === false) {
                self::fail('并发授权码换票进程启动失败');
            }
            if (isset($pipes[0])) {
                fclose($pipes[0]);
            }
            $processes[] = $process;
            $pipeSets[] = $pipes;
        }

        $statuses = [];
        foreach ($processes as $index => $process) {
            foreach ([1, 2] as $pipeIndex) {
                if (isset($pipeSets[$index][$pipeIndex])) {
                    fclose($pipeSets[$index][$pipeIndex]);
                }
            }
            $statuses[] = proc_close($process);
        }
        sort($statuses);
        self::assertSame([0, 2], $statuses, '两个独立连接同时重放同一授权码时，必须恰好一个成功、一个被一次性消费拦截');
        $results = [];
        foreach ($resultFiles as $resultFile) {
            self::assertFileExists($resultFile);
            $content = file_get_contents($resultFile);
            self::assertIsString($content);
            $results[] = $content;
            unlink($resultFile);
        }
        sort($results);
        self::assertSame(['invalid_grant', 'success'], $results);
    }

    public function testPortalConsentSecurityCenterRevocationAndSessionOffline(): void
    {
        $fixture = self::fixture();
        $platformSessionsBefore = IamSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_session'));
        $portal = self::$kernel->portalSessions->login($fixture['tenant_code'], $fixture['login_name'], $fixture['password']);
        self::assertSame(
            $platformSessionsBefore,
            IamSql::int(self::$conn->fetchOne('SELECT COUNT(*) FROM sand_system_session')),
            '门户登录不得写平台后台会话表',
        );
        self::assertSame('__Host-sandiam_session', \Sandadmin\Module\SandIam\PortalSessionService::COOKIE_NAME);
        $identity = self::$kernel->portalSessions->authenticate(IamSql::str($portal['session_token']));
        $application = self::$kernel->store->applicationByClientId($fixture['client_id']);
        self::assertNotNull($application);
        $pkce = self::pkce();
        $authorizeInput = [
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ];

        try {
            self::$kernel->oauth->authorizePortal(
                $authorizeInput,
                $identity['user'],
                IamSql::str($identity['session']['auth_time']),
            );
            self::fail('门户首次授权必须先经过用户确认');
        } catch (SandIamException $error) {
            self::assertSame('consent_required', $error->oauthError);
        }

        self::$kernel->oauth->approveConsent([
            'client_id' => $fixture['client_id'],
            'scope' => 'openid profile',
            'redirect_uri' => 'https://client.example/callback',
        ], $identity['user']);
        $grant = self::$kernel->oauth->authorizePortal(
            $authorizeInput,
            $identity['user'],
            IamSql::str($identity['session']['auth_time']),
        );
        self::assertStringContainsString('code=', IamSql::str($grant['redirect_uri']));

        $center = self::$kernel->portalSessions->securityCenter(
            IamSql::int($identity['user']['id']),
            IamSql::int($identity['session']['id']),
        );
        self::assertCount(1, $center['sessions']);
        self::assertCount(1, $center['authorized_apps']);
        self::assertTrue((bool) ($center['sessions'][0]['is_current'] ?? false));
        self::assertSame($fixture['client_id'], $center['authorized_apps'][0]['client_id'] ?? null);

        self::$kernel->portalSessions->revokeConsent(
            IamSql::int($identity['user']['id']),
            IamSql::int($center['authorized_apps'][0]['id'] ?? null),
        );
        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'authorization_code',
                'code' => IamSql::str($grant['code']),
                'redirect_uri' => 'https://client.example/callback',
                'code_verifier' => $pkce['verifier'],
            ]);
            self::fail('撤销授权后，未交换授权码不得继续换新令牌家族');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }
        try {
            self::$kernel->users->authenticateAccessToken($fixture['access_token']);
            self::fail('撤销授权后，该应用已签发令牌家族必须失效');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }

        $secondPortal = self::$kernel->portalSessions->login($fixture['tenant_code'], $fixture['login_name'], $fixture['password']);
        $secondIdentity = self::$kernel->portalSessions->authenticate(IamSql::str($secondPortal['session_token']));
        self::$kernel->portalSessions->offlineSession(
            IamSql::int($secondIdentity['user']['id']),
            IamSql::int($secondIdentity['session']['id']),
        );
        try {
            self::$kernel->portalSessions->authenticate(IamSql::str($secondPortal['session_token']));
            self::fail('下线后的门户会话不得继续使用');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }
    }

    public function testUserinfoIntrospectionAndRevocationUseOwningClientOnly(): void
    {
        $fixture = self::fixture();
        $token = self::grantAccessToken($fixture, 'openid profile email');
        $accessToken = IamSql::str($token['access_token']);
        $refreshToken = IamSql::str($token['refresh_token']);
        $authenticated = self::$kernel->users->authenticateAccessToken($accessToken);

        $userinfo = self::$kernel->oauth->userinfo($accessToken);
        self::assertSame((string) IamSql::int($authenticated['user']['id']), $userinfo['sub'] ?? null);
        self::assertSame($fixture['login_name'], $userinfo['preferred_username'] ?? null);
        try {
            self::$kernel->oauth->userinfo('not-a-real-token');
            self::fail('无效令牌不得通过 UserInfo');
        } catch (SandIamException $error) {
            self::assertSame('invalid_token', $error->oauthError);
        }

        $active = self::$kernel->oauth->introspect([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $accessToken,
        ]);
        self::assertTrue((bool) ($active['active'] ?? false));
        self::assertSame('access_token', $active['token_type'] ?? null);
        self::assertSame('openid profile email', $active['scope'] ?? null);

        $otherFixture = self::fixture();
        $crossClient = self::$kernel->oauth->introspect([
            'client_id' => $otherFixture['client_id'],
            'client_secret' => $otherFixture['client_secret'],
            'token' => $accessToken,
        ]);
        self::assertFalse((bool) ($crossClient['active'] ?? true), '其他应用不得内省出本应用令牌细节');

        self::$kernel->oauth->revoke([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $refreshToken,
        ]);
        $revoked = self::$kernel->oauth->introspect([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $refreshToken,
        ]);
        self::assertFalse((bool) ($revoked['active'] ?? true));
        try {
            self::$kernel->users->authenticateAccessToken($accessToken);
            self::fail('Refresh Token 撤销必须吊销整条令牌家族');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }
    }

    public function testPortalAuthorizationCodeFlowOverRealHttpWithFormTokenEndpoint(): void
    {
        $fixture = self::fixture();
        $server = WebmanTestServer::shared();
        $crossSite = $server->request('POST', '/api/iam/v1/auth/portal-login', [
            'tenant_code' => $fixture['tenant_code'],
            'login_name' => $fixture['login_name'],
            'password' => $fixture['password'],
        ]);
        self::assertSame(403, $crossSite['status'], $crossSite['body']);
        $login = $server->request('POST', '/api/iam/v1/auth/portal-login', [
            'tenant_code' => $fixture['tenant_code'],
            'login_name' => $fixture['login_name'],
            'password' => $fixture['password'],
        ], null, ['X-Sandiam-Portal: 1']);
        self::assertSame(200, $login['status'], $login['body']);
        $cookieHeader = $login['headers']['set-cookie'] ?? null;
        self::assertIsString($cookieHeader);
        $cookie = explode(';', $cookieHeader, 2)[0];
        self::assertStringStartsWith('__Host-sandiam_session=', $cookie);

        $pkce = self::pkce();
        $authorizeQuery = [
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => 'http-flow-state',
            'nonce' => 'http-flow-nonce',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ];
        $authorizePath = '/api/iam/v1/oauth/authorize?' . http_build_query($authorizeQuery, '', '&', PHP_QUERY_RFC3986);
        $silentPath = $authorizePath . '&prompt=none';
        $silentLogin = $server->request('GET', $silentPath);
        self::assertSame(302, $silentLogin['status'], $silentLogin['body']);
        $silentLoginLocation = $silentLogin['headers']['location'] ?? '';
        self::assertStringStartsWith('https://client.example/callback?', $silentLoginLocation);
        self::assertStringContainsString('error=login_required', $silentLoginLocation);
        $silentConsent = $server->request('GET', $silentPath, [], null, ['Cookie: ' . $cookie]);
        self::assertSame(302, $silentConsent['status'], $silentConsent['body']);
        $silentConsentLocation = $silentConsent['headers']['location'] ?? '';
        self::assertStringStartsWith('https://client.example/callback?', $silentConsentLocation);
        self::assertStringContainsString('error=consent_required', $silentConsentLocation);
        $needsConsent = $server->request('GET', $authorizePath, [], null, ['Cookie: ' . $cookie]);
        self::assertSame(302, $needsConsent['status']);
        self::assertStringStartsWith('/portal/authorize?', $needsConsent['headers']['location'] ?? '');

        $approved = $server->request('POST', '/api/iam/v1/oauth/consent', [
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid profile email',
            'state' => 'http-flow-state',
        ], null, [
            'Cookie: ' . $cookie,
            'X-Sandiam-Portal: 1',
        ]);
        self::assertSame(200, $approved['status'], $approved['body']);

        $authorized = $server->request('GET', $authorizePath, [], null, ['Cookie: ' . $cookie]);
        self::assertSame(302, $authorized['status']);
        $location = $authorized['headers']['location'] ?? null;
        self::assertIsString($location);
        self::assertStringStartsWith('https://client.example/callback?', $location);
        $parts = parse_url($location);
        self::assertIsArray($parts);
        parse_str(IamSql::str($parts['query'] ?? null), $callbackQuery);
        $code = $callbackQuery['code'] ?? null;
        self::assertIsString($code);
        self::assertSame('http-flow-state', $callbackQuery['state'] ?? null);

        $basic = 'Basic ' . base64_encode($fixture['client_id'] . ':' . $fixture['client_secret']);
        $token = $server->requestForm('POST', '/api/iam/v1/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $pkce['verifier'],
        ], null, ['Authorization: ' . $basic]);
        self::assertSame(200, $token['status'], $token['body']);
        $tokenJson = $token['json'];
        self::assertIsArray($tokenJson);
        $accessToken = $tokenJson['access_token'] ?? null;
        $refreshToken = $tokenJson['refresh_token'] ?? null;
        self::assertIsString($accessToken);
        self::assertIsString($refreshToken);
        self::assertSame('http-flow-nonce', self::jwtPayload(IamSql::str($tokenJson['id_token'] ?? null))['nonce'] ?? null);

        $userinfo = $server->request('GET', '/api/iam/v1/oauth/userinfo', [], $accessToken);
        self::assertSame(200, $userinfo['status'], $userinfo['body']);
        self::assertSame($fixture['login_name'], ($userinfo['json'] ?? [])['preferred_username'] ?? null);
        $missingUserinfo = $server->request('GET', '/api/iam/v1/oauth/userinfo');
        self::assertSame(401, $missingUserinfo['status']);
        self::assertSame('Bearer realm="sandiam"', $missingUserinfo['headers']['www-authenticate'] ?? null);
        $invalidUserinfo = $server->request('GET', '/api/iam/v1/oauth/userinfo', [], 'not-a-real-token');
        self::assertSame(401, $invalidUserinfo['status']);
        self::assertSame(
            'Bearer realm="sandiam", error="invalid_token"',
            $invalidUserinfo['headers']['www-authenticate'] ?? null,
        );

        $introspected = $server->requestForm('POST', '/api/iam/v1/oauth/introspect', [
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $accessToken,
        ]);
        self::assertSame(200, $introspected['status'], $introspected['body']);
        self::assertSame(true, ($introspected['json'] ?? [])['active'] ?? null);

        $revoked = $server->requestForm('POST', '/api/iam/v1/oauth/revoke', [
            'token' => $refreshToken,
        ], null, ['Authorization: ' . $basic]);
        self::assertSame(200, $revoked['status'], $revoked['body']);
        self::assertSame('', $revoked['body']);
        $inactive = $server->requestForm('POST', '/api/iam/v1/oauth/introspect', [
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'token' => $accessToken,
        ]);
        self::assertSame(false, ($inactive['json'] ?? [])['active'] ?? null);

        $sessionToken = rawurldecode(substr($cookie, strlen('__Host-sandiam_session=')));
        $identity = self::$kernel->portalSessions->authenticate($sessionToken);
        self::$kernel->portalSessions->offlineSession(
            IamSql::int($identity['user']['id']),
            IamSql::int($identity['session']['id']),
        );
        $stale = $server->request('GET', $authorizePath, [], null, ['Cookie: ' . $cookie]);
        self::assertSame(302, $stale['status'], $stale['body']);
        self::assertStringStartsWith('/portal/login?next=', $stale['headers']['location'] ?? '');
    }

    public function testClientManagementRotationScopeTrimAndTenantIsolation(): void
    {
        $fixture = self::fixture();
        $created = self::$kernel->clients->create(
            $fixture['access_token'],
            $fixture['tenant_code'],
            '第二阶段自建应用',
            ['https://managed.example/callback'],
            false,
            ['openid', 'profile'],
        );
        $managed = $created['application'];
        $managedClientId = IamSql::str($managed['client_id']);
        self::assertSame(['openid', 'profile'], ScopePolicy::applicationScopes($managed));

        $publicCreated = self::$kernel->clients->create(
            $fixture['access_token'],
            $fixture['tenant_code'],
            '第二阶段公共应用',
            ['https://public.example/callback'],
            true,
            ['openid'],
        );
        try {
            self::$kernel->clients->rotateSecret(
                $fixture['access_token'],
                IamSql::str(($publicCreated['application'] ?? [])['client_id'] ?? null),
            );
            self::fail('公共客户端不得轮换出不存在的密钥');
        } catch (SandIamException $error) {
            self::assertSame('invalid_request', $error->oauthError);
        }

        try {
            self::$kernel->clients->create(
                $fixture['access_token'],
                $fixture['tenant_code'],
                '非法回调应用',
                ['https://managed.example/callback/evil'],
                false,
                ['openid', 'profile', 'not-a-real-scope'],
            );
            self::fail('客户端管理不得接收白名单外 scope');
        } catch (SandIamException $error) {
            self::assertSame('invalid_scope', $error->oauthError);
        }

        $rotated = self::$kernel->clients->rotateSecret($fixture['access_token'], $managedClientId);
        self::assertNotSame(IamSql::str($created['client_secret']), $rotated['client_secret']);
        $portal = self::$kernel->portalSessions->login($fixture['tenant_code'], $fixture['login_name'], $fixture['password']);
        $identity = self::$kernel->portalSessions->authenticate(IamSql::str($portal['session_token']));
        self::$kernel->oauth->approveConsent([
            'client_id' => $managedClientId,
            'scope' => 'openid profile',
            'redirect_uri' => 'https://managed.example/callback',
        ], $identity['user']);
        $pkce = self::pkce();
        $grant = self::$kernel->oauth->authorizePortal([
            'client_id' => $managedClientId,
            'redirect_uri' => 'https://managed.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $identity['user'], IamSql::str($identity['session']['auth_time']));
        try {
            self::$kernel->oauth->token([
                'client_id' => $managedClientId,
                'client_secret' => IamSql::str($created['client_secret']),
                'grant_type' => 'authorization_code',
                'code' => IamSql::str($grant['code']),
                'redirect_uri' => 'https://managed.example/callback',
                'code_verifier' => $pkce['verifier'],
            ]);
            self::fail('轮换前的旧客户端密钥必须失效');
        } catch (SandIamException $error) {
            self::assertSame('invalid_client', $error->oauthError);
        }
        $rotatedGrant = self::$kernel->oauth->authorizePortal([
            'client_id' => $managedClientId,
            'redirect_uri' => 'https://managed.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $identity['user'], IamSql::str($identity['session']['auth_time']));
        $exchanged = self::$kernel->oauth->token([
            'client_id' => $managedClientId,
            'client_secret' => IamSql::str($rotated['client_secret']),
            'grant_type' => 'authorization_code',
            'code' => IamSql::str($rotatedGrant['code']),
            'redirect_uri' => 'https://managed.example/callback',
            'code_verifier' => $pkce['verifier'],
        ]);
        self::assertArrayHasKey('access_token', $exchanged);

        $changed = self::$kernel->clients->update(
            $fixture['access_token'],
            $managedClientId,
            '第二阶段自建应用改名',
            ['https://managed.example/new-callback'],
            ['openid'],
        );
        self::assertSame('第二阶段自建应用改名', $changed['name'] ?? null);
        try {
            self::$kernel->oauth->authorize([
                'client_id' => $managedClientId,
                'redirect_uri' => 'https://managed.example/callback',
                'response_type' => 'code',
                'scope' => 'openid',
                'code_challenge' => $pkce['challenge'],
                'code_challenge_method' => 'S256',
            ], $fixture['access_token']);
            self::fail('更新白名单后旧回调地址必须被拒绝');
        } catch (SandIamException $error) {
            self::assertSame('invalid_request', $error->oauthError);
        }

        $listed = self::$kernel->clients->list($fixture['access_token']);
        $listedIds = array_map(static fn (array $row): string => IamSql::str($row['client_id'] ?? null), $listed);
        self::assertContains($managedClientId, $listedIds);
        $otherFixture = self::fixture();
        self::assertNotContains($otherFixture['client_id'], $listedIds, '客户端列表不得跨租户泄露');
        try {
            self::$kernel->clients->rotateSecret($otherFixture['access_token'], $managedClientId);
            self::fail('其他租户不得轮换本租户客户端密钥');
        } catch (SandIamException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testPasswordResetIsSingleUseRevokesSessionsAndDoesNotEnumerate(): void
    {
        $fixture = self::fixture();
        $missing = self::$kernel->users->requestPasswordReset($fixture['tenant_code'], 'missing_' . $fixture['login_name']);
        self::assertFalse((bool) $missing['created']);
        self::assertNull($missing['reset_token']);

        $portal = self::$kernel->portalSessions->login($fixture['tenant_code'], $fixture['login_name'], $fixture['password']);
        $pkce = self::pkce();
        $outstanding = self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => 'openid profile',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $fixture['access_token']);
        $reset = self::$kernel->users->requestPasswordReset($fixture['tenant_code'], $fixture['login_name']);
        self::assertTrue((bool) $reset['created']);
        $resetToken = $reset['reset_token'];
        self::assertIsString($resetToken);
        $nextPassword = 'reset-password-' . bin2hex(random_bytes(5));
        self::$kernel->users->resetPassword($fixture['tenant_code'], $fixture['login_name'], $resetToken, $nextPassword);

        try {
            self::$kernel->oauth->token([
                'client_id' => $fixture['client_id'],
                'client_secret' => $fixture['client_secret'],
                'grant_type' => 'authorization_code',
                'code' => IamSql::str($outstanding['code']),
                'redirect_uri' => 'https://client.example/callback',
                'code_verifier' => $pkce['verifier'],
            ]);
            self::fail('重置密码后，未交换授权码不得继续换新令牌家族');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }
        try {
            self::$kernel->users->resetPassword($fixture['tenant_code'], $fixture['login_name'], $resetToken, $nextPassword);
            self::fail('找回密码票据必须一次性消费');
        } catch (SandIamException $error) {
            self::assertSame('invalid_grant', $error->oauthError);
        }
        try {
            self::$kernel->portalSessions->authenticate(IamSql::str($portal['session_token']));
            self::fail('重置密码必须下线既有门户会话');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }
        try {
            self::$kernel->users->authenticateAccessToken($fixture['access_token']);
            self::fail('重置密码必须吊销既有令牌家族');
        } catch (SandIamException $error) {
            self::assertSame('unauthorized', $error->oauthError);
        }
        $login = self::$kernel->users->login($fixture['tenant_code'], $fixture['client_id'], $fixture['login_name'], $nextPassword);
        self::assertNotEmpty($login['access_token']);
    }

    /**
     * @param array{tenant_code:string,client_id:string,client_secret:string,login_name:string,password:string,access_token:string,refresh_token:string} $fixture
     * @return array<string,mixed>
     */
    private static function grantAccessToken(array $fixture, string $scope): array
    {
        $pkce = self::pkce();
        $grant = self::$kernel->oauth->authorize([
            'client_id' => $fixture['client_id'],
            'redirect_uri' => 'https://client.example/callback',
            'response_type' => 'code',
            'scope' => $scope,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ], $fixture['access_token']);

        return self::$kernel->oauth->token([
            'client_id' => $fixture['client_id'],
            'client_secret' => $fixture['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $grant['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $pkce['verifier'],
        ]);
    }

    /** @param array<string,mixed> $body */
    private static function iamJsonRequest(string $method, string $path, string $token, array $body): Request
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);
        $length = strlen($json);

        return new Request("{$method} {$path} HTTP/1.1\r\nHost: iam.example.test\r\nAuthorization: Bearer {$token}\r\nContent-Type: application/json\r\nContent-Length: {$length}\r\n\r\n{$json}");
    }

    /** @return array<string,mixed> */
    private static function jwtHeader(string $token): array
    {
        $parts = explode('.', $token);
        self::assertCount(3, $parts);
        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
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


    private static function iamRequest(string $path, ?string $token): Request
    {
        $authorization = $token === null ? '' : "Authorization: Bearer {$token}\r\n";

        return new Request("GET {$path} HTTP/1.1\r\nHost: iam.example.test\r\n{$authorization}\r\n");
    }
}
