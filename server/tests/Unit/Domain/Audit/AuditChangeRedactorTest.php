<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditChangeRedactor;

/** changes 写前脱敏：用户上下文个人信息、任意模块口令/密钥键、形状与 null 保留。 */
final class AuditChangeRedactorTest extends TestCase
{
    public function testUserPersonalFieldsAreRedacted(): void
    {
        $changes = [
            'nickname' => ['before' => '张三', 'after' => '李四'],
            'email' => ['before' => 'a@example.com', 'after' => 'b@example.com'],
            'phone' => ['before' => '13700000001', 'after' => '13700000002'],
            'name' => ['before' => '张三', 'after' => '王五'],
        ];

        $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

        foreach (['nickname', 'email', 'phone', 'name'] as $key) {
            $entry = $redacted[$key] ?? null;
            self::assertIsArray($entry);
            self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['before'] ?? null);
            self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['after'] ?? null);
        }
    }

    public function testNonUserNameIsKept(): void
    {
        foreach (['dept', 'post', 'role', 'dict'] as $targetType) {
            $changes = ['name' => ['before' => '旧名称', 'after' => '新名称']];

            $redacted = AuditChangeRedactor::redact($targetType, $targetType, $changes);

            $entry = $redacted['name'] ?? null;
            self::assertIsArray($entry);
            self::assertSame('旧名称', $entry['before'] ?? null, $targetType . ' 的 name 不应脱敏');
            self::assertSame('新名称', $entry['after'] ?? null, $targetType . ' 的 name 不应脱敏');
        }
    }

    public function testUserModuleWithNonUserTargetIsKept(): void
    {
        $changes = ['name' => ['before' => '旧名称', 'after' => '新名称']];

        $redacted = AuditChangeRedactor::redact('user', 'dept', $changes);

        $entry = $redacted['name'] ?? null;
        self::assertIsArray($entry);
        self::assertSame('旧名称', $entry['before'] ?? null);
    }

    public function testSecretKeysAreRedactedInAnyModule(): void
    {
        $secretKeys = [
            // TaskDispatcher::FORBIDDEN_KEYS 全清单
            'password',
            'passwd',
            'pwd',
            'secret',
            'token',
            'apikey',
            'api_key',
            'appsecret',
            'app_secret',
            'privatekey',
            'private_key',
            'credential',
            'credentials',
            'authorization',
            'cookie',
            'session',
            // redactor 既有口令/验证码类键
            'password_hash',
            'access_key',
            'login_ticket',
            'sms_code',
            'captcha_answer',
            'recovery_code',
            'recovery_codes',
            'totp_code',
            'verification_code',
            'second_factor_code',
            'otpauth_url',
        ];
        foreach (['user', 'dept', 'announcement', 'plugin'] as $module) {
            foreach ($secretKeys as $key) {
                $changes = [$key => ['before' => 'old-value', 'after' => 'new-value']];

                $redacted = AuditChangeRedactor::redact($module, $module, $changes);

                $entry = $redacted[$key] ?? null;
                self::assertIsArray($entry);
                self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['before'] ?? null, $module . '.' . $key);
                self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['after'] ?? null, $module . '.' . $key);
            }
        }
    }

    public function testCompoundCredentialKeysAreRedacted(): void
    {
        // reviewer 指出的复合凭据键：按非字母数字切词后命中核心词即脱敏
        $compoundKeys = [
            'old_password',
            'new_password',
            'access_token',
            'refresh_token',
            'client_secret',
            'session',
            'credentials',
            'app_secret',
            'session_id',
            'deploy_private_key',
        ];
        foreach ($compoundKeys as $key) {
            $changes = [$key => ['before' => 'old-value', 'after' => 'new-value']];

            $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

            $entry = $redacted[$key] ?? null;
            self::assertIsArray($entry);
            self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['before'] ?? null, $key);
            self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['after'] ?? null, $key);
        }
    }

    public function testSecretKeyMatchingIsCaseInsensitiveAndCamelAware(): void
    {
        foreach (['Password', 'PASSWORD', 'accessToken', 'AccessToken', 'CLIENT_SECRET', 'ApiKey'] as $key) {
            $changes = [$key => 'plain-secret'];

            $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

            self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted[$key] ?? null, $key);
        }
    }

    public function testNonSecretMetadataWithCredentialWordIsRedactedByDesign(): void
    {
        // 宁严勿宽的有意取舍：password_changed_time/password_updated_time 这类
        // 非秘密元数据命中核心词 password 会被误脱敏，代价低于漏脱敏凭据。
        $changes = ['password_changed_time' => ['before' => '2026-01-01 00:00:00', 'after' => '2026-12-01 00:00:00']];

        $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

        $entry = $redacted['password_changed_time'] ?? null;
        self::assertIsArray($entry);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $entry['before'] ?? null);
    }

    public function testUnlistedFieldsAreKept(): void
    {
        $changes = [
            'title' => ['before' => '旧标题', 'after' => '新标题'],
            'scope' => ['before' => 'all', 'after' => 'dept'],
            'fingerprint' => 'abc123',
            'kid' => 'deploy-main',
            'keyboard' => 'in-stock',
            'status' => ['before' => 1, 'after' => 2],
        ];

        $redacted = AuditChangeRedactor::redact('announcement', 'announcement', $changes);

        self::assertSame($changes, $redacted);
    }

    public function testFingerprintSurvivesInPluginContext(): void
    {
        $changes = [
            'action' => 'package_trust_add',
            'kid' => 'deploy-main',
            'fingerprint' => 'deadbeef',
            'time' => '2026-12-02T00:00:00Z',
        ];

        $redacted = AuditChangeRedactor::redact('plugin', 'package_trust_key', $changes);

        self::assertSame($changes, $redacted);
    }

    public function testNullValuesStayNull(): void
    {
        $changes = [
            'nickname' => ['before' => null, 'after' => '李四'],
            'email' => ['before' => 'a@example.com', 'after' => null],
        ];

        $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

        $nickname = $redacted['nickname'] ?? null;
        self::assertIsArray($nickname);
        self::assertTrue(array_key_exists('before', $nickname));
        self::assertSame(null, $nickname['before']);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $nickname['after'] ?? null);
        $email = $redacted['email'] ?? null;
        self::assertIsArray($email);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $email['before'] ?? null);
        self::assertTrue(array_key_exists('after', $email));
        self::assertSame(null, $email['after']);
    }

    public function testKeyShapeIsPreserved(): void
    {
        $changes = [
            'nickname' => ['before' => '张三', 'after' => '李四'],
            'dept_id' => ['before' => 1, 'after' => 2],
        ];

        $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

        self::assertSame(['nickname', 'dept_id'], array_keys($redacted));
        $nickname = $redacted['nickname'] ?? null;
        self::assertIsArray($nickname);
        self::assertSame(['before', 'after'], array_keys($nickname));
        $deptId = $redacted['dept_id'] ?? null;
        self::assertIsArray($deptId);
        self::assertSame(1, $deptId['before'] ?? null);
        self::assertSame(2, $deptId['after'] ?? null);
    }

    public function testDirectScalarSecretIsRedacted(): void
    {
        $changes = ['token' => 'plain-token-value'];

        $redacted = AuditChangeRedactor::redact('plugin', 'package_trust_key', $changes);

        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['token'] ?? null);
    }

    public function testNonDiffArraySecretIsReplacedWholesale(): void
    {
        // 只有 before/after diff 保留键形状；其他数组命中后整体替换为占位符
        $changes = ['credentials' => ['username' => 'u', 'password' => 'p']];

        $redacted = AuditChangeRedactor::redact('user', 'user', $changes);

        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['credentials'] ?? null);
    }

    public function testEmptyChangesStayEmpty(): void
    {
        self::assertSame([], AuditChangeRedactor::redact('user', 'user', []));
    }
}
