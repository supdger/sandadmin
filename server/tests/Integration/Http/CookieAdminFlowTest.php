<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Security\RecoveryCode;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Tests\Support\UserFixture;

/** 真实 HTTP 全链路：Cookie 登录、强制改密、组织切换、后台 CRUD、公告已读、越权与登出吊销。 */
final class CookieAdminFlowTest extends TestCase
{
    public function testCookieLoginForcedPasswordOrgCrudReadAndLogoutFlow(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移 PostgreSQL 或 MySQL');
        }
        $params = DatabaseUrlParser::parse($url);
        $connection = DriverManager::getConnection($params);
        $port = self::freePort();
        $channelPort = self::freePort();
        $server = dirname(__DIR__, 3);
        $started = false;
        try {
            $suffix = bin2hex(random_bytes(4));
            $username = 'flow_' . $suffix;
            $oldPassword = 'Aa1Old' . $suffix;
            $newPassword = 'Aa1New' . $suffix;
            $userId = UserFixture::ensureUser($connection, '137' . substr(str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 0, 8), '全链路用户', '全链路部门');
            $connection->update('sand_system_user', [
                'username' => $username,
                'password_hash' => password_hash($oldPassword, PASSWORD_ARGON2ID),
                'password_policy_tier' => 'admin',
                'must_change_password' => true,
                'must_change_reason' => 'temp',
                'is_super' => true,
                'is_admin' => true,
                'status' => 1,
            ], ['id' => $userId]);
            $connection->executeStatement('DELETE FROM sand_system_auth_throttle');
            [$memberOrgId, $forbiddenOrgId] = $this->seedOrganizations($connection, $userId);
            $memberTargetId = UserFixture::ensureUser($connection, '138' . substr(str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 0, 8), '组织成员目标', '组织成员部门');

            $environment = $this->serverEnvironment($params, $port, $channelPort);
            [$startCode, $startOutput] = self::shell($server, $environment, 'php start.php start', true);
            self::assertSame(0, $startCode, $startOutput);
            $started = true;
            $this->waitLive($port);
            $client = new Client(['base_uri' => 'http://127.0.0.1:' . $port, 'http_errors' => false, 'timeout' => 10, 'proxy' => ['no' => ['127.0.0.1', 'localhost']]]);


            $evilOrigin = $client->post('/api/auth/login', [
                'headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'https://evil.example.com'],
                'json' => ['username' => $username, 'password' => $oldPassword],
            ]);
            self::assertSame(403, $evilOrigin->getStatusCode(), (string) $evilOrigin->getBody());
            self::assertSame('', $evilOrigin->getHeaderLine('Set-Cookie'));
            $missingLegacyMarker = $client->post('/api/auth/login', [
                'headers' => ['Accept' => 'application/json', 'Origin' => 'https://admin.example.com'],
                'json' => ['username' => $username, 'password' => $oldPassword],
            ]);
            self::assertSame(403, $missingLegacyMarker->getStatusCode(), (string) $missingLegacyMarker->getBody());

            for ($index = 0; $index < 3; $index++) {
                $wrongLogin = $client->post('/api/auth/login', [
                    'headers' => $this->headers(),
                    'json' => ['username' => $username, 'password' => 'wrong-password'],
                ]);
                self::assertSame(401, $wrongLogin->getStatusCode(), (string) $wrongLogin->getBody());
                self::assertSame(4002, self::body((string) $wrongLogin->getBody())['code'] ?? null);
            }
            $withoutCaptcha = $client->post('/api/auth/login', [
                'headers' => $this->headers(),
                'json' => ['username' => $username, 'password' => $oldPassword],
            ]);
            self::assertSame(401, $withoutCaptcha->getStatusCode(), (string) $withoutCaptcha->getBody());
            self::assertSame(4001, self::body((string) $withoutCaptcha->getBody())['code'] ?? null);

            $wrongCaptcha = $client->get('/api/auth/captcha', ['headers' => $this->headers()]);
            self::assertSame(200, $wrongCaptcha->getStatusCode(), (string) $wrongCaptcha->getBody());
            $wrongCaptchaPayload = self::body((string) $wrongCaptcha->getBody())['data'] ?? [];
            self::assertIsArray($wrongCaptchaPayload);
            $wrongCaptchaId = $wrongCaptchaPayload['captchaId'] ?? null;
            self::assertIsString($wrongCaptchaId);
            $wrongImageUrl = $wrongCaptchaPayload['imageDataUrl'] ?? null;
            self::assertIsString($wrongImageUrl);
            self::assertStringStartsWith('data:image/png;base64,', $wrongImageUrl);
            $wrongVerify = $client->post('/api/auth/captcha/verify', [
                'headers' => $this->headers(),
                'json' => ['captchaId' => $wrongCaptchaId, 'points' => [0, 0, 0, 0, 0, 0]],
            ]);
            self::assertSame(422, $wrongVerify->getStatusCode(), (string) $wrongVerify->getBody());
            $wrongVerifyAgain = $client->post('/api/auth/captcha/verify', [
                'headers' => $this->headers(),
                'json' => ['captchaId' => $wrongCaptchaId, 'points' => [0, 0, 0, 0, 0, 0]],
            ]);
            self::assertSame(422, $wrongVerifyAgain->getStatusCode(), (string) $wrongVerifyAgain->getBody());

            $captcha = $client->get('/api/auth/captcha', ['headers' => $this->headers()]);
            self::assertSame(200, $captcha->getStatusCode(), (string) $captcha->getBody());
            $captchaPayload = self::body((string) $captcha->getBody())['data'] ?? [];
            self::assertIsArray($captchaPayload);
            $captchaId = $captchaPayload['captchaId'] ?? null;
            self::assertIsString($captchaId);
            $imageDataUrl = $captchaPayload['imageDataUrl'] ?? null;
            self::assertIsString($imageDataUrl);
            self::assertStringStartsWith('data:image/png;base64,', $imageDataUrl);
            $rawCenters = $connection->fetchOne('SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ?', [$captchaId]);
            $centers = is_array($rawCenters) ? $rawCenters : (is_string($rawCenters) ? json_decode($rawCenters, true) : null);
            self::assertIsArray($centers);
            self::assertCount(6, $centers);
            $points = [];
            foreach (array_values($centers) as $point) {
                if (!is_numeric($point)) {
                    self::fail('验证码坐标必须是数字');
                }
                $points[] = (int) $point;
            }
            self::assertGreaterThanOrEqual($points[0], $points[2]);
            self::assertGreaterThanOrEqual($points[2], $points[4]);
            $verifiedCaptcha = $client->post('/api/auth/captcha/verify', [
                'headers' => $this->headers(),
                'json' => ['captchaId' => $captchaId, 'points' => $points],
            ]);
            self::assertSame(200, $verifiedCaptcha->getStatusCode(), (string) $verifiedCaptcha->getBody());
            $verifiedPayload = self::body((string) $verifiedCaptcha->getBody())['data'] ?? [];
            self::assertIsArray($verifiedPayload);
            self::assertTrue($verifiedPayload['verified'] ?? false);
            self::assertSame($captchaId, $verifiedPayload['login_ticket'] ?? null);
            $verifyReplay = $client->post('/api/auth/captcha/verify', [
                'headers' => $this->headers(),
                'json' => ['captchaId' => $captchaId, 'points' => $points],
            ]);
            self::assertSame(422, $verifyReplay->getStatusCode(), (string) $verifyReplay->getBody());

            $legacyLogin = $client->post('/api/auth/login', [
                'headers' => $this->headers(),
                'json' => ['username' => $username, 'password' => $oldPassword, 'login_ticket' => $captchaId],
            ]);
            self::assertSame(200, $legacyLogin->getStatusCode(), (string) $legacyLogin->getBody());
            $legacyLoginBody = self::body((string) $legacyLogin->getBody());
            self::assertSame(200, $legacyLoginBody['code'] ?? null);
            $legacyLoginPayload = is_array($legacyLoginBody['data'] ?? null) ? $legacyLoginBody['data'] : [];
            self::assertArrayNotHasKey('access_token', $legacyLoginPayload);
            self::assertNotSame('', self::cookie($legacyLogin));
            self::assertSame(0, self::intValue($connection->fetchOne('SELECT COUNT(*) FROM sand_system_login_captcha WHERE captcha_key = ?', [$captchaId])));
            $accountThrottleHash = hash('sha256', 'login-guard|account|login:' . $username);
            $pairThrottleHash = hash('sha256', 'login-guard|pair|login:' . $username . '|127.0.0.1');
            self::assertSame(0, self::intValue($connection->fetchOne(
                "SELECT COUNT(*) FROM sand_system_auth_throttle WHERE (subject_kind = 'account' AND subject_hash = :accountHash) OR (subject_kind = 'device' AND subject_hash = :pairHash)",
                ['accountHash' => $accountThrottleHash, 'pairHash' => $pairThrottleHash],
            )));

            $login = $client->post('/api/admin/v1/auth/login', [
                'headers' => $this->headers(),
                'json' => ['username' => $username, 'password' => $oldPassword],
            ]);
            self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
            $loginBody = self::body((string) $login->getBody());
            self::assertSame('OK', $loginBody['code'] ?? null);
            $loginPayload = is_array($loginBody['data'] ?? null) ? $loginBody['data'] : [];
            self::assertTrue($loginPayload['must_change_password'] ?? false);
            self::assertArrayNotHasKey('access_token', $loginPayload);
            self::assertArrayNotHasKey('session_token', $loginPayload);
            self::assertArrayNotHasKey('token', $loginPayload);
            self::assertSame(43200, $loginPayload['expires_in'] ?? null);
            $oldCookie = self::cookie($login);
            self::assertNotSame('', $oldCookie);
            $cookieHeader = $login->getHeaderLine('Set-Cookie');
            self::assertStringContainsString('HttpOnly', $cookieHeader);
            self::assertStringContainsString('SameSite=Lax', $cookieHeader);
            self::assertStringContainsString('Path=/', $cookieHeader);
            self::assertStringContainsString('Max-Age=43200', $cookieHeader);

            $meBefore = $client->get('/api/admin/v1/me', ['headers' => $this->headers($oldCookie)]);
            self::assertSame(200, $meBefore->getStatusCode(), (string) $meBefore->getBody());

            $force = $client->post('/api/auth/password/force-change', [
                'headers' => $this->headers($oldCookie),
                'json' => ['oldPassword' => $oldPassword, 'newPassword' => $newPassword],
            ]);
            self::assertSame(200, $force->getStatusCode(), (string) $force->getBody());
            $forceBody = self::body((string) $force->getBody());
            self::assertSame(200, $forceBody['code'] ?? null);
            $newCookie = self::cookie($force);
            self::assertNotSame('', $newCookie);
            self::assertNotSame($oldCookie, $newCookie);
            $mustChange = $connection->fetchOne('SELECT must_change_password FROM sand_system_user WHERE id = ?', [$userId]);
            self::assertTrue($mustChange === false || $mustChange === 0 || $mustChange === '0' || $mustChange === 'f');
            $oldSessionCount = self::intValue($connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_session WHERE user_id = ? AND token_hash = ? AND revoked_time IS NOT NULL',
                [$userId, hash('sha256', $oldCookie)],
            ));
            self::assertSame(1, $oldSessionCount);
            $oldAfter = $client->get('/api/admin/v1/me', ['headers' => $this->headers($oldCookie)]);
            self::assertSame(401, $oldAfter->getStatusCode());
            $me = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie)]);
            self::assertSame(200, $me->getStatusCode(), (string) $me->getBody());
            $mePayload = self::data((string) $me->getBody());
            self::assertSame('1', self::stringValue($mePayload['current_org_id'] ?? null));

            self::enableMfa($connection, $userId);
            $connection->executeStatement(
                "UPDATE sand_system_session SET access_scope = 'general', sudo_scope = 'general', sudo_until_time = ? WHERE user_id = ? AND token_hash = ?",
                [gmdate('Y-m-d H:i:s', time() + 600), $userId, hash('sha256', $newCookie)],
            );

            $switched = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie, (string) $memberOrgId)]);
            self::assertSame(200, $switched->getStatusCode(), (string) $switched->getBody());
            self::assertSame((string) $memberOrgId, self::stringValue(self::data((string) $switched->getBody())['current_org_id'] ?? null));
            $forbidden = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie, (string) $forbiddenOrgId)]);
            self::assertSame(403, $forbidden->getStatusCode(), (string) $forbidden->getBody());
            $context = $client->post('/api/admin/v1/org/context', [
                'headers' => $this->headers($newCookie, null, 'switch-org-' . $suffix),
                'json' => ['org_id' => (string) $memberOrgId],
            ]);
            self::assertSame(200, $context->getStatusCode(), (string) $context->getBody());
            self::assertSame((string) $memberOrgId, self::data((string) $context->getBody())['current_org_id'] ?? null);
            $contextForbidden = $client->post('/api/admin/v1/org/context', [
                'headers' => $this->headers($newCookie, null, 'switch-forbidden-org-' . $suffix),
                'json' => ['org_id' => (string) $forbiddenOrgId],
            ]);
            self::assertSame(403, $contextForbidden->getStatusCode(), (string) $contextForbidden->getBody());

            $orgName = '契约组织' . $suffix;
            $orgCreated = $client->post('/api/admin/v1/orgs', [
                'headers' => $this->headers($newCookie, null, 'create-org-' . $suffix),
                'json' => ['name' => $orgName, 'user_ids' => [(string) $memberTargetId]],
            ]);
            self::assertSame(200, $orgCreated->getStatusCode(), (string) $orgCreated->getBody());
            $org = self::data((string) $orgCreated->getBody());
            $contractOrgId = $org['id'] ?? null;
            self::assertIsString($contractOrgId);
            self::assertSame(2, $org['member_count'] ?? null);
            $orgUpdated = $client->put('/api/admin/v1/orgs/' . $contractOrgId, [
                'headers' => $this->headers($newCookie),
                'json' => ['name' => $orgName . '改', 'status' => 1, 'base_version' => $org['update_time'] ?? ''],
            ]);
            self::assertSame(200, $orgUpdated->getStatusCode(), (string) $orgUpdated->getBody());
            self::assertSame($orgName . '改', self::data((string) $orgUpdated->getBody())['name'] ?? null);
            $members = $client->get('/api/admin/v1/orgs/' . $contractOrgId . '/members', ['headers' => $this->headers($newCookie)]);
            self::assertSame(200, $members->getStatusCode(), (string) $members->getBody());
            self::assertSame(2, self::data((string) $members->getBody())['total'] ?? null);
            $memberRemoved = $client->delete('/api/admin/v1/orgs/' . $contractOrgId . '/members/' . $memberTargetId, ['headers' => $this->headers($newCookie, null, 'remove-org-member-' . $suffix)]);
            self::assertSame(200, $memberRemoved->getStatusCode(), (string) $memberRemoved->getBody());
            self::assertSame(0, self::intValue($connection->fetchOne('SELECT COUNT(*) FROM sand_system_org_member WHERE org_id = ? AND user_id = ?', [(int) $contractOrgId, $memberTargetId])));
            $orgDeleted = $client->delete('/api/admin/v1/orgs/' . $contractOrgId, ['headers' => $this->headers($newCookie, null, 'delete-org-' . $suffix)]);
            self::assertSame(200, $orgDeleted->getStatusCode(), (string) $orgDeleted->getBody());
            self::assertNotNull($connection->fetchOne('SELECT delete_time FROM sand_system_org WHERE id = ?', [(int) $contractOrgId]));

            $configKey = 'flow.test_' . strtolower($suffix);
            $configCreated = $client->post('/api/admin/v1/system/configs', [
                'headers' => $this->headers($newCookie, (string) $memberOrgId, 'create-config-' . $suffix),
                'json' => ['scope' => 'org', 'config_key' => $configKey, 'value_text' => 'one'],
            ]);
            self::assertSame(200, $configCreated->getStatusCode(), (string) $configCreated->getBody());
            $config = self::data((string) $configCreated->getBody());
            $configId = $config['id'] ?? null;
            self::assertIsString($configId);
            $configListOrg = $client->get('/api/admin/v1/system/configs?scope=org', ['headers' => $this->headers($newCookie, (string) $memberOrgId)]);
            self::assertSame(200, $configListOrg->getStatusCode(), (string) $configListOrg->getBody());
            $configItems = self::data((string) $configListOrg->getBody())['items'] ?? [];
            self::assertTrue(is_array($configItems) && in_array($configId, array_column($configItems, 'id'), true));
            $configCross = $client->get('/api/admin/v1/system/configs/' . $configId, ['headers' => $this->headers($newCookie)]);
            self::assertSame(404, $configCross->getStatusCode(), (string) $configCross->getBody());
            $configUpdated = $client->put('/api/admin/v1/system/configs/' . $configId, [
                'headers' => $this->headers($newCookie, (string) $memberOrgId),
                'json' => ['value_text' => 'two', 'base_version' => $config['update_time'] ?? ''],
            ]);
            self::assertSame(200, $configUpdated->getStatusCode(), (string) $configUpdated->getBody());
            self::assertSame('two', self::data((string) $configUpdated->getBody())['value_text'] ?? null);
            $configDeleted = $client->delete('/api/admin/v1/system/configs/' . $configId, ['headers' => $this->headers($newCookie, (string) $memberOrgId, 'delete-config-' . $suffix)]);
            self::assertSame(200, $configDeleted->getStatusCode(), (string) $configDeleted->getBody());
            self::assertNotNull($connection->fetchOne('SELECT delete_time FROM sand_system_config_value WHERE id = ?', [(int) $configId]));

            $deptName = '全链路部门' . $suffix;
            $created = $client->post('/api/admin/v1/depts', [
                'headers' => $this->headers($newCookie, null, 'create-dept-' . $suffix),
                'json' => ['name' => $deptName, 'sort' => 1, 'status' => 1],
            ]);
            self::assertSame(200, $created->getStatusCode(), (string) $created->getBody());
            $dept = self::data((string) $created->getBody());
            $deptId = $dept['id'] ?? null;
            self::assertIsString($deptId);
            self::assertSame($deptName, $dept['name'] ?? null);
            $updated = $client->put('/api/admin/v1/depts/' . $deptId, [
                'headers' => $this->headers($newCookie),
                'json' => ['name' => $deptName . '改', 'sort' => 2, 'status' => 1, 'base_version' => $dept['update_time'] ?? ''],
            ]);
            self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
            self::assertSame($deptName . '改', self::data((string) $updated->getBody())['name'] ?? null);
            $deleted = $client->delete('/api/admin/v1/depts/' . $deptId, ['headers' => $this->headers($newCookie, null, 'delete-dept-' . $suffix)]);
            self::assertSame(200, $deleted->getStatusCode(), (string) $deleted->getBody());
            self::assertSame(0, self::intValue($connection->fetchOne('SELECT COUNT(*) FROM sand_system_dept WHERE id = ?', [(int) $deptId])));

            $announcementId = $this->seedAnnouncement($connection, $userId, $suffix);
            $read = $client->post('/api/admin/v1/announcements/' . $announcementId . '/read', [
                'headers' => $this->headers($newCookie, null, 'read-announcement-' . $suffix),
                'json' => [],
            ]);
            self::assertSame(200, $read->getStatusCode(), (string) $read->getBody());
            self::assertSame(1, self::intValue($connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_announcement_read WHERE announcement_id = ? AND user_id = ?',
                [$announcementId, $userId],
            )));

            $conversation = $client->post('/api/admin/v1/ai/conversations', [
                'headers' => $this->headers($newCookie, null, 'create-ai-' . $suffix),
                'json' => ['title' => '组织隔离验证'],
            ]);
            self::assertSame(200, $conversation->getStatusCode(), (string) $conversation->getBody());
            $conversationId = self::data((string) $conversation->getBody())['id'] ?? null;
            self::assertIsString($conversationId);
            $crossRead = $client->get('/api/admin/v1/ai/conversations/' . $conversationId . '/messages', [
                'headers' => $this->headers($newCookie, (string) $memberOrgId),
            ]);
            self::assertSame(404, $crossRead->getStatusCode(), (string) $crossRead->getBody());

            $this->assertPermissionBoundaries($client, $connection, $userId, $suffix);

            $badOriginHeaders = $this->headers($newCookie);
            $badOriginHeaders['Origin'] = 'https://evil.example.com';
            $badOrigin = $client->post('/api/admin/v1/auth/refresh', ['headers' => $badOriginHeaders, 'json' => []]);
            self::assertSame(403, $badOrigin->getStatusCode(), (string) $badOrigin->getBody());
            $missingMarkerHeaders = $this->headers($newCookie);
            unset($missingMarkerHeaders['X-Requested-With']);
            $missingMarker = $client->post('/api/admin/v1/auth/refresh', ['headers' => $missingMarkerHeaders, 'json' => []]);
            self::assertSame(403, $missingMarker->getStatusCode(), (string) $missingMarker->getBody());

            $refresh = $client->post('/api/admin/v1/auth/refresh', ['headers' => $this->headers($newCookie), 'json' => []]);
            self::assertSame(200, $refresh->getStatusCode(), (string) $refresh->getBody());
            $refreshedCookie = self::cookie($refresh);
            self::assertNotSame('', $refreshedCookie);
            self::assertNotSame($newCookie, $refreshedCookie);
            $beforeRefreshCookie = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie)]);
            self::assertSame(401, $beforeRefreshCookie->getStatusCode());
            $newCookie = $refreshedCookie;
            $afterRefresh = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie)]);
            self::assertSame(200, $afterRefresh->getStatusCode(), (string) $afterRefresh->getBody());

            $dialect = SqlDialect::fromConnection($connection);
            $connection->executeStatement(
                'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression(31, 'minute') . ' WHERE token_hash = ?',
                [hash('sha256', $newCookie)],
            );
            $idleExpired = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie)]);
            self::assertSame(401, $idleExpired->getStatusCode(), (string) $idleExpired->getBody());
            $connection->executeStatement(
                'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP WHERE token_hash = ?',
                [hash('sha256', $newCookie)],
            );
            $idleRestored = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie)]);
            self::assertSame(200, $idleRestored->getStatusCode(), (string) $idleRestored->getBody());

            $logout = $client->post('/api/admin/v1/auth/logout', ['headers' => $this->headers($newCookie), 'json' => []]);
            self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());
            $revoked = self::intValue($connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_session WHERE user_id = ? AND token_hash = ? AND revoked_time IS NOT NULL',
                [$userId, hash('sha256', $newCookie)],
            ));
            self::assertSame(1, $revoked);
            $afterLogout = $client->get('/api/admin/v1/me', ['headers' => $this->headers($newCookie)]);
            self::assertSame(401, $afterLogout->getStatusCode());
        } finally {
            if ($started) {
                self::shell($server, $this->serverEnvironment($params, $port, $channelPort), 'php start.php stop');
            }
            $connection->close();
        }
    }

    /** 用真实登录和真实角色权限验证：读码不能写，登录日志先看本人授权。 */
    private function assertPermissionBoundaries(Client $client, Connection $connection, int $createdBy, string $suffix): void
    {
        $limitedUserId = UserFixture::ensureUser($connection, '139' . substr(str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 0, 8), '权限边界用户', '权限边界部门');
        $limitedUsername = 'limit_' . $suffix;
        $limitedPassword = 'Aa1Limited' . $suffix;
        $dialect = SqlDialect::fromConnection($connection);
        $false = $dialect->booleanValue(false);
        $connection->update('sand_system_user', [
            'username' => $limitedUsername,
            'password_hash' => password_hash($limitedPassword, PASSWORD_ARGON2ID),
            'password_policy_tier' => 'normal',
            'must_change_password' => $false,
            'must_change_reason' => null,
            'is_super' => $false,
            'is_admin' => $false,
            'status' => 1,
        ], ['id' => $limitedUserId]);

        $roleRow = $dialect->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_role (name, code, data_scope, status, created_by) VALUES (:name, :code, :scope, 1, :created_by)',
            ['name' => '权限边界' . $suffix, 'code' => 'rb_' . $suffix, 'scope' => 'self', 'created_by' => $createdBy],
            'sand_system_role',
            ['id'],
        );
        $roleId = is_numeric($roleRow['id'] ?? null) ? (int) $roleRow['id'] : 0;
        self::assertGreaterThan(0, $roleId);
        $connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'ai:studio:index']);
        $connection->insert('sand_system_user_role', ['user_id' => $limitedUserId, 'role_id' => $roleId]);

        // 前半段已经用真实失败请求验证过防爆破；MFA 连贯两步本身需要多次合法登录，
        // 这里只重置测试计数桶，不改运行中的限流规则。
        $connection->executeStatement('DELETE FROM sand_system_auth_throttle');
        $recoveryCode = self::enableMfa($connection, $limitedUserId);
        $passwordStep = $client->post('/api/admin/v1/auth/login', [
            'headers' => $this->headers(),
            'json' => ['username' => $limitedUsername, 'password' => $limitedPassword],
        ]);
        self::assertSame(200, $passwordStep->getStatusCode(), (string) $passwordStep->getBody());
        $passwordStepPayload = self::data((string) $passwordStep->getBody());
        self::assertTrue($passwordStepPayload['mfa_required'] ?? false);
        self::assertArrayNotHasKey('access_token', $passwordStepPayload);
        self::assertSame('', self::cookie($passwordStep));
        $mfaTicket = $passwordStepPayload['mfa_ticket'] ?? null;
        self::assertIsString($mfaTicket);

        $wrongMfa = $client->post('/api/admin/v1/auth/login', [
            'headers' => $this->headers(),
            'json' => [
                'username' => $limitedUsername,
                'password' => $limitedPassword,
                'mfa_ticket' => $mfaTicket,
                'second_factor_code' => '000000',
            ],
        ]);
        self::assertSame(422, $wrongMfa->getStatusCode(), (string) $wrongMfa->getBody());
        $replayedTicket = $client->post('/api/admin/v1/auth/login', [
            'headers' => $this->headers(),
            'json' => [
                'username' => $limitedUsername,
                'password' => $limitedPassword,
                'mfa_ticket' => $mfaTicket,
                'second_factor_code' => $recoveryCode,
            ],
        ]);
        self::assertSame(422, $replayedTicket->getStatusCode(), (string) $replayedTicket->getBody());
        self::assertSame('', self::cookie($replayedTicket));

        $secondPasswordStep = $client->post('/api/admin/v1/auth/login', [
            'headers' => $this->headers(),
            'json' => ['username' => $limitedUsername, 'password' => $limitedPassword],
        ]);
        self::assertSame(200, $secondPasswordStep->getStatusCode(), (string) $secondPasswordStep->getBody());
        $secondTicket = self::data((string) $secondPasswordStep->getBody())['mfa_ticket'] ?? null;
        self::assertIsString($secondTicket);
        self::assertNotSame($mfaTicket, $secondTicket);
        $login = $client->post('/api/admin/v1/auth/login', [
            'headers' => $this->headers(),
            'json' => [
                'username' => $limitedUsername,
                'password' => $limitedPassword,
                'mfa_ticket' => $secondTicket,
                'second_factor_code' => $recoveryCode,
            ],
        ]);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        self::assertArrayNotHasKey('access_token', self::data((string) $login->getBody()));
        $cookie = self::cookie($login);
        self::assertNotSame('', $cookie);
        self::assertSame(1, self::intValue($connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_mfa_recovery_code WHERE user_id = ? AND used_time IS NOT NULL',
            [$limitedUserId],
        )));

        $read = $client->get('/api/admin/v1/ai/conversations', ['headers' => $this->headers($cookie)]);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getBody());
        $writeDenied = $client->post('/api/admin/v1/ai/conversations', [
            'headers' => $this->headers($cookie, null, 'ai-write-denied-' . $suffix),
            'json' => ['title' => '读码不能写'],
        ]);
        self::assertSame(403, $writeDenied->getStatusCode(), (string) $writeDenied->getBody());

        $logsDenied = $client->get('/api/admin/v1/login-logs', ['headers' => $this->headers($cookie)]);
        self::assertSame(403, $logsDenied->getStatusCode(), (string) $logsDenied->getBody());
        $connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'system:login-log:index']);
        $logs = $client->get('/api/admin/v1/login-logs', ['headers' => $this->headers($cookie)]);
        self::assertSame(200, $logs->getStatusCode(), (string) $logs->getBody());
        self::assertSame('self', self::data((string) $logs->getBody())['scope'] ?? null);

        $connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'ai:studio:write']);
        $writeAllowed = $client->post('/api/admin/v1/ai/conversations', [
            'headers' => $this->headers($cookie, null, 'ai-write-allowed-' . $suffix),
            'json' => ['title' => '写码可以写'],
        ]);
        self::assertSame(200, $writeAllowed->getStatusCode(), (string) $writeAllowed->getBody());

        $connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'ops:config-transfer:import']);
        $connection->executeStatement(
            "UPDATE sand_system_session SET access_scope = 'general', sudo_scope = 'general', sudo_until_time = ? WHERE token_hash = ?",
            [gmdate('Y-m-d H:i:s', time() + 600), hash('sha256', $cookie)],
        );
        $dictionaryCode = 'flow_dict_' . strtolower($suffix);
        $platformKey = 'flow.platform_test_' . strtolower($suffix);
        $transferPayload = json_encode([
            'format' => 'sandadmin.config-dictionary.v1',
            'kind' => 'all',
            'exported_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'config' => [[
                'scope' => 'platform',
                'owner_key' => 'platform',
                'config_key' => $platformKey,
                'value_text' => 'blocked',
            ]],
            'dictionary' => [[
                'type' => ['code' => $dictionaryCode, 'name' => '流程字典' . $suffix, 'kind' => 'enum', 'remark' => null],
                'items' => [[
                    'label' => '非默认',
                    'value' => 'off',
                    'parent_value' => null,
                    'color' => null,
                    'is_default' => false,
                    'status' => 1,
                    'sort' => 1,
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $precheck = $client->post('/api/admin/v1/ops/config-transfers/imports/precheck', [
            'headers' => $this->headers($cookie, null, 'transfer-precheck-' . $suffix),
            'multipart' => [[
                'name' => 'file',
                'contents' => $transferPayload,
                'filename' => 'import.json',
            ]],
        ]);
        self::assertSame(200, $precheck->getStatusCode(), (string) $precheck->getBody());
        $batchId = self::data((string) $precheck->getBody())['batch_id'] ?? null;
        self::assertIsString($batchId);
        $confirmDenied = $client->post('/api/admin/v1/ops/config-transfers/imports/' . $batchId . '/confirm', [
            'headers' => $this->headers($cookie, null, 'transfer-confirm-denied-' . $suffix),
            'json' => [],
        ]);
        self::assertSame(403, $confirmDenied->getStatusCode(), (string) $confirmDenied->getBody());
        self::assertSame(0, self::intValue($connection->fetchOne('SELECT COUNT(*) FROM sand_system_config_value WHERE config_key = ?', [$platformKey])));
        self::assertSame(0, self::intValue($connection->fetchOne('SELECT COUNT(*) FROM sand_system_dict_type WHERE code = ?', [$dictionaryCode])));

        $connection->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'system:config:platform:update']);
        $confirmAllowed = $client->post('/api/admin/v1/ops/config-transfers/imports/' . $batchId . '/confirm', [
            'headers' => $this->headers($cookie, null, 'transfer-confirm-allowed-' . $suffix),
            'json' => [],
        ]);
        self::assertSame(200, $confirmAllowed->getStatusCode(), (string) $confirmAllowed->getBody());
        self::assertSame(1, self::intValue($connection->fetchOne('SELECT COUNT(*) FROM sand_system_config_value WHERE config_key = ? AND value_text = ?', [$platformKey, 'blocked'])));
        self::assertSame(1, self::intValue($connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_dict_item i JOIN sand_system_dict_type t ON t.id = i.type_id WHERE t.code = ? AND i.is_default = false',
            [$dictionaryCode],
        )));

        $connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression(6, 'minute') . ' WHERE token_hash = ?',
            [hash('sha256', $cookie)],
        );
        $idleExpired = $client->get('/api/admin/v1/ai/conversations', ['headers' => $this->headers($cookie)]);
        self::assertSame(401, $idleExpired->getStatusCode(), (string) $idleExpired->getBody());
    }

    /** @return array{int, int} */
    private function seedOrganizations(Connection $connection, int $userId): array
    {
        $memberOrgId = $this->createOrg($connection);
        $connection->insert('sand_system_org_member', [
            'org_id' => $memberOrgId,
            'user_id' => $userId,
            'is_default' => SqlDialect::fromConnection($connection)->isMysql() ? 0 : 'false',
            'status' => 1,
        ]);
        $forbiddenOrgId = $this->createOrg($connection);

        return [$memberOrgId, $forbiddenOrgId];
    }

    private function createOrg(Connection $connection): int
    {
        $dialect = SqlDialect::fromConnection($connection);
        $row = $dialect->insertAndReturn(
            $connection,
            "INSERT INTO sand_system_org (code, name, status) VALUES ('pending', '组织上下文测试', 1)",
            [],
            'sand_system_org',
            ['id'],
        );
        $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        self::assertGreaterThan(0, $id);
        $connection->executeStatement('UPDATE sand_system_org SET code = ?, name = ? WHERE id = ?', ['org_' . $id, '组织' . $id, $id]);

        return $id;
    }

    private function seedAnnouncement(Connection $connection, int $userId, string $suffix): int
    {
        $dialect = SqlDialect::fromConnection($connection);
        $row = $dialect->insertAndReturn(
            $connection,
            "INSERT INTO sand_system_announcement (title, content, scope, level, pinned, state, published_time, created_by, updated_by) VALUES (:title, :content, 'all', 'normal', false, 'published', CURRENT_TIMESTAMP, :by, :by)",
            ['title' => '全链路公告' . $suffix, 'content' => '公告正文', 'by' => $userId],
            'sand_system_announcement',
            ['id'],
        );
        $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    /** @return array<string, string> */
    private function headers(?string $cookie = null, ?string $orgId = null, ?string $idempotencyKey = null): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'Origin' => 'https://admin.example.com',
        ];
        if ($cookie !== null) {
            $headers['Cookie'] = SessionCookie::NAME . '=' . $cookie;
        }
        if ($orgId !== null) {
            $headers['X-Org-Id'] = $orgId;
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    private static function cookie(\Psr\Http\Message\ResponseInterface $response): string
    {
        foreach ($response->getHeader('Set-Cookie') as $line) {
            if (preg_match('/(?:^|;\s*)' . preg_quote(SessionCookie::NAME, '/') . '=([0-9a-f]{64})/', $line, $match) === 1) {
                return $match[1];
            }
        }

        return '';
    }

    /** @return array<string, mixed> */
    private static function body(string $raw): array
    {
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, $raw);
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function data(string $raw): array
    {
        $body = self::body($raw);
        self::assertSame('OK', $body['code'] ?? null, $raw);
        $data = $body['data'] ?? null;
        self::assertIsArray($data, $raw);
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** 种入能被服务端真实解密的 TOTP 凭据和一枚恢复码，返回明文恢复码。 */
    private static function enableMfa(Connection $connection, int $userId): string
    {
        $crypto = new Crypto(EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('c', 32)), ''));
        $dialect = SqlDialect::fromConnection($connection);
        $connection->insert('sand_system_mfa_credential', [
            'user_id' => $userId,
            'secret_ciphertext' => $crypto->encrypt(Totp::generateSecret()),
            'confirmed_time' => $dialect->formatTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ]);
        $recoveryCode = 'ABCD-EFGH-JKLM-NPQR';
        $digest = RecoveryCode::digest($recoveryCode);
        self::assertIsString($digest);
        $connection->insert('sand_system_mfa_recovery_code', [
            'user_id' => $userId,
            'code_hash' => $digest,
        ]);

        return $recoveryCode;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function serverEnvironment(array $params, int $port, int $channelPort): array
    {
        return [
            'DB_TYPE' => self::param($params, 'driver') === 'pdo_mysql' ? 'mysql' : 'pgsql',
            'DB_HOST' => self::param($params, 'host') ?: '127.0.0.1',
            'DB_PORT' => self::param($params, 'port'),
            'DB_NAME' => self::param($params, 'dbname'),
            'DB_USER' => self::param($params, 'user'),
            'DB_PASSWORD' => self::param($params, 'password'),
            'SANDADMIN_SERVER_LISTEN' => 'http://127.0.0.1:' . $port,
            'SANDADMIN_CHANNEL_PORT' => (string) $channelPort,
            'SANDADMIN_WEB_WORKERS' => '2',
            'SANDADMIN_TASK_WORKERS' => '0',
            'SANDADMIN_INSTANCES' => '1',
            'APP_ENV' => 'dev',
            'APP_DEBUG' => 'true',
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(str_repeat('c', 32)),
            'SAND_RATE_LIMIT_DRIVER' => 'db',
            'SAND_GUARD_DRIVER' => 'db',
            'SAND_GUARD_FAILURE_THRESHOLD' => '20',
            'SAND_GUARD_LOCK_THRESHOLD' => '30',
            'SAND_QUOTA_DRIVER' => 'redis',
            'REDIS_PORT' => '9',
            'SAND_SITE_ORIGIN' => 'https://admin.example.com',
            'SAND_SESSION_NORMAL_IDLE_SECONDS' => '300',
            'SAND_IDGEN_NODE_RANGE' => '0-1023',
            'SAND_IDGEN_NODE_ID' => '0',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
        ];
    }

    /** @param array<string, mixed> $params */
    private static function param(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<string, string> $environment
     * @return array{0: int, 1: string}
     */
    private static function shell(string $directory, array $environment, string $command, bool $background = false): array
    {
        $prefix = [];
        foreach ($environment as $name => $value) {
            $prefix[] = $name . '=' . escapeshellarg($value);
        }
        $log = $background ? $directory . '/runtime/test-cookie-flow-server.log' : tempnam(sys_get_temp_dir(), 'sand-cookie-flow-');
        self::assertIsString($log);
        $line = 'cd ' . escapeshellarg($directory) . ' && ' . implode(' ', $prefix) . ' ' . $command
            . ' >' . escapeshellarg($log) . ' 2>&1' . ($background ? ' &' : '');
        exec($line, result_code: $code);
        if ($background) {
            return [$code, ''];
        }
        $content = file_get_contents($log);
        unlink($log);

        return [$code, is_string($content) ? trim($content) : ''];
    }

    private function waitLive(int $port): void
    {
        for ($index = 0; $index < 80; $index++) {
            $handle = curl_init('http://127.0.0.1:' . $port . '/health/live');
            if ($handle instanceof \CurlHandle) {
                curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($handle, CURLOPT_NOPROXY, '127.0.0.1,localhost');
                curl_setopt($handle, CURLOPT_TIMEOUT, 2);
                $raw = curl_exec($handle);
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                curl_close($handle);
                if ($status === 200 && is_string($raw)) {
                    return;
                }
            }
            usleep(150000);
        }
        self::fail('webman 测试服务未在端口就绪');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);
        $parts = explode(':', $name);

        return (int) end($parts);
    }
}
