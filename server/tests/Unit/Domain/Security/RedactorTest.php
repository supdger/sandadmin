<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\RedactionRule;
use Sandadmin\Domain\Security\RedactionRules;
use Sandadmin\Domain\Security\Redactor;
use Sandadmin\Domain\Security\SensitiveKind;

final class RedactorTest extends TestCase
{
    public function testRuleTableCoversPasswordTokenSecretPhoneIdCardAndEmail(): void
    {
        $kinds = array_map(
            static fn (RedactionRule $rule): string => $rule->kind->value,
            RedactionRules::all(),
        );
        sort($kinds);

        self::assertSame(['email', 'id_card', 'password', 'phone', 'secret', 'token'], $kinds);
    }

    public function testCredentialFieldsAreFullyMaskedRecursively(): void
    {
        $redacted = (new Redactor())->redactContext([
            'password' => 'password-plain-1',
            'access_token' => 'token-plain-2',
            'client_secret' => 'secret-plain-3',
            'access_key' => 'access-plain-4',
            'crypto_key' => 'crypto-plain-5',
            'master_key' => 'master-plain-6',
            'nested' => [
                'authorization' => 'Bearer token-plain-4',
                'cookie' => 'session=token-plain-5',
            ],
        ]);

        self::assertSame('[REDACTED]', $redacted['password']);
        self::assertSame('[REDACTED]', $redacted['access_token']);
        self::assertSame('[REDACTED]', $redacted['client_secret']);
        self::assertSame('[REDACTED]', $redacted['access_key']);
        self::assertSame('[REDACTED]', $redacted['crypto_key']);
        self::assertSame('[REDACTED]', $redacted['master_key']);
        $nested = $redacted['nested'];
        self::assertIsArray($nested);
        self::assertSame('[REDACTED]', $nested['authorization']);
        self::assertSame('[REDACTED]', $nested['cookie']);
    }

    public function testPasswordAliasAccessKeyAndMasterKeyLabelsAreMasked(): void
    {
        $redacted = (new Redactor())->redactText(
            'passwd=passwd-plain-11 access_key=access-plain-11 crypto_key=crypto-plain-11 master_key=master-plain-11',
        );

        self::assertSame(
            'passwd=[REDACTED] access_key=[REDACTED] crypto_key=[REDACTED] master_key=[REDACTED]',
            $redacted,
        );
    }

    public function testBareTokenLongHexAndEmailAreMasked(): void
    {
        $hex = str_repeat('a1b2', 16);
        $redacted = (new Redactor())->redactText('Bearer ' . $hex . ' raw=' . $hex . ' mail a.b+c@example.com');

        self::assertStringNotContainsString($hex, $redacted);
        self::assertStringNotContainsString('a.b+c@example.com', $redacted);
        self::assertSame('[REDACTED] raw=[REDACTED] mail [REDACTED]', $redacted);
    }

    public function testPhoneAndIdCardUsePartialMasks(): void
    {
        $redactor = new Redactor();

        self::assertSame('联系电话 138****5678', $redactor->redactText('联系电话 13812345678'));
        self::assertSame(
            '证件 1101**********777X',
            $redactor->redactText('证件 11010119900307777X'),
        );
    }

    public function testFreeTextCredentialKeyValuesAreMasked(): void
    {
        $redacted = (new Redactor())->redactText(
            'password=abc123 "token":"tok secret value" authorization: Bearer abc.def.ghi',
        );

        self::assertStringNotContainsString('abc123', $redacted);
        self::assertStringNotContainsString('tok secret value', $redacted);
        self::assertStringNotContainsString('abc.def.ghi', $redacted);
        self::assertSame('password=[REDACTED] "token":"[REDACTED]" authorization: [REDACTED]', $redacted);
    }

    public function testShortPassportAndCertificateValuesUseConservativeMasks(): void
    {
        $redactor = new Redactor();

        self::assertSame('passport=[REDACTED]', $redactor->redactText('passport=E12345678'));
        self::assertSame(
            'certificate_number=[REDACTED]',
            $redactor->redactText('certificate_number=AB123456'),
        );
    }

    public function testEscapedJsonCredentialValueIsMasked(): void
    {
        $redacted = (new Redactor())->redactText('{\\"password\\":\\"escaped-secret-89\\",\\"user\\":\\"bob\\"}');

        self::assertSame('{\\"password\\":\\"[REDACTED]\\",\\"user\\":\\"bob\\"}', $redacted);
        self::assertStringNotContainsString('escaped-secret-89', $redacted);
    }

    public function testEscapedJsonNumericCredentialValueIsMasked(): void
    {
        $redacted = (new Redactor())->redactText('{\\"password\\":123456,\\"user\\":\\"bob\\"}');

        self::assertSame('{\\"password\\":[REDACTED],\\"user\\":\\"bob\\"}', $redacted);
        self::assertStringNotContainsString('123456', $redacted);
    }

    public function testUriPasswordIsMaskedWithoutRemovingWholeDsn(): void
    {
        $redacted = (new Redactor())->redactText('连接 pgsql://user:dsn-secret-88@host:5432/db 失败');

        self::assertSame('连接 pgsql://user:[REDACTED]@host:5432/db 失败', $redacted);
        self::assertStringNotContainsString('dsn-secret-88', $redacted);
    }

    public function testCamelAndHyphenatedApiKeyLabelsAreMasked(): void
    {
        $redactor = new Redactor();

        self::assertSame('apiKey=[REDACTED]', $redactor->redactText('apiKey=camel-secret-91'));
        self::assertSame('api-key=[REDACTED]', $redactor->redactText('api-key=hyphen-secret-91'));
    }

    public function testThrowableContextKeepsClassButMasksMessageAndDropsArguments(): void
    {
        $redacted = (new Redactor())->redactContext([
            'exception' => new \RuntimeException('token=throw-secret-71'),
        ]);

        $exception = $redacted['exception'];
        self::assertIsArray($exception);
        self::assertSame(\RuntimeException::class, $exception['class']);
        self::assertSame('token=[REDACTED]', $exception['message']);
        self::assertArrayNotHasKey('trace', $exception);
    }

    public function testTrackingIdentifierFieldsArePreservedInContext(): void
    {
        $hex = '0123456789abcdef0123456789abcdef';
        $redacted = (new Redactor())->redactContext([
            'request_id' => $hex,
            'trace_id' => $hex,
            'task_id' => $hex,
            'run_id' => $hex,
            'attempt_id' => $hex,
            'correlation_id' => $hex,
            'span_id' => $hex,
        ]);

        foreach (['request_id', 'trace_id', 'task_id', 'run_id', 'attempt_id', 'correlation_id', 'span_id'] as $field) {
            self::assertSame($hex, $redacted[$field], $field);
        }
    }

    public function testLabeledTrackingIdentifiersArePreservedInTextJsonAndEscapedJson(): void
    {
        $hex = '0123456789abcdef0123456789abcdef';
        $redactor = new Redactor();

        self::assertSame('request_id=' . $hex, $redactor->redactText('request_id=' . $hex));
        self::assertSame(
            '{"request_id":"' . $hex . '"}',
            $redactor->redactText('{"request_id":"' . $hex . '"}'),
        );
        self::assertSame(
            '{\\"request_id\\":\\"' . $hex . '\\"}',
            $redactor->redactText('{\\"request_id\\":\\"' . $hex . '\\"}'),
        );
        self::assertSame('X-Request-Id: ' . $hex, $redactor->redactText('X-Request-Id: ' . $hex));
        self::assertSame('x-request-id: ' . $hex, $redactor->redactText('x-request-id: ' . $hex));
    }

    public function testBareAndSensitiveLabeledLongHexRemainMasked(): void
    {
        $hex = '0123456789abcdef0123456789abcdef';
        $redacted = (new Redactor())->redactText(
            'bare=' . $hex . ' token=' . $hex . ' secret=' . $hex . ' access_key=' . $hex,
        );

        self::assertSame('bare=[REDACTED] token=[REDACTED] secret=[REDACTED] access_key=[REDACTED]', $redacted);
        self::assertStringNotContainsString($hex, $redacted);
    }

    public function testUnsafeTrackingIdentifierValueIsNotExempted(): void
    {
        $hex = '0123456789abcdef0123456789abcdef';
        $redacted = (new Redactor())->redactText('request_id="' . $hex . ' broken"');

        self::assertSame('request_id="[REDACTED] broken"', $redacted);
        self::assertStringNotContainsString($hex, $redacted);
    }

    public function testSensitiveKindEnumMatchesRuleTableCases(): void
    {
        self::assertSame('password', SensitiveKind::Password->value);
        self::assertSame('token', SensitiveKind::Token->value);
        self::assertSame('secret', SensitiveKind::Secret->value);
        self::assertSame('phone', SensitiveKind::Phone->value);
        self::assertSame('id_card', SensitiveKind::IdCard->value);
        self::assertSame('email', SensitiveKind::Email->value);
    }
}
