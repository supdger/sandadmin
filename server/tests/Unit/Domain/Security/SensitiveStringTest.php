<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\SensitiveString;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;

final class SensitiveStringTest extends TestCase
{
    private const PLAINTEXT = 'correct-horse-sensitive-9284';

    public function testToStringReturnsRedactedMask(): void
    {
        $sensitive = $this->sensitive();

        self::assertSame('[REDACTED]', (string) $sensitive);
    }

    public function testVarExportDoesNotExposePlaintext(): void
    {
        $exported = var_export($this->sensitive(), true);

        self::assertStringNotContainsString(self::PLAINTEXT, $exported);
        self::assertStringContainsString('SensitiveString::__set_state', $exported);
    }

    public function testJsonEncodeOutputsMaskInsteadOfPlaintext(): void
    {
        $json = json_encode(['secret' => $this->sensitive()], JSON_UNESCAPED_UNICODE);

        self::assertIsString($json);
        self::assertStringNotContainsString(self::PLAINTEXT, $json);
        self::assertStringContainsString('[REDACTED]', $json);
    }

    public function testExceptionMessageDoesNotExposePlaintextWhenStringified(): void
    {
        $error = new \RuntimeException('写入失败，敏感值=' . $this->sensitive());

        self::assertStringNotContainsString(self::PLAINTEXT, $error->getMessage());
        self::assertStringContainsString('[REDACTED]', $error->getMessage());
    }

    public function testSerializeDoesNotExposePlaintextAndCanRevealAfterUnserialize(): void
    {
        $sensitive = $this->sensitive();
        $serialized = serialize($sensitive);

        self::assertStringNotContainsString(self::PLAINTEXT, $serialized);
        $copy = unserialize($serialized, ['allowed_classes' => [SensitiveString::class]]);
        if (!$copy instanceof SensitiveString) {
            self::fail('反序列化结果不是 SensitiveString');
        }
        self::assertSame(self::PLAINTEXT, $copy->reveal(self::cipher()));
    }

    public function testRevealRoundTripsThroughFieldCipherBackedByKeyProvider(): void
    {
        $sensitive = $this->sensitive();

        self::assertSame(self::PLAINTEXT, $sensitive->reveal(self::cipher()));
        self::assertStringNotContainsString(self::PLAINTEXT, $sensitive->getCiphertext());
    }

    public function testSetStateAcceptsExportedCiphertextWithoutPlaintext(): void
    {
        $sensitive = $this->sensitive();
        $copy = SensitiveString::__set_state(['ciphertext' => $sensitive->getCiphertext()]);

        self::assertSame(self::PLAINTEXT, $copy->reveal(self::cipher()));
    }

    private function sensitive(): SensitiveString
    {
        return SensitiveString::protect(self::PLAINTEXT, self::cipher());
    }

    private static function cipher(): Crypto
    {
        $entry = 'v1=' . base64_encode(str_repeat('k', 32));

        return new Crypto(EnvKeyProvider::fromSpec($entry, ''));
    }
}
