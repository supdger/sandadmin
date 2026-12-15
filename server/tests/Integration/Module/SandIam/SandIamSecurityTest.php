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
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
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
        IntegrationSnowflakeFactory::remountRuntime();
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
