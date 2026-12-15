<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\Totp;

final class TotpTest extends TestCase
{
    public function testRfc6238Sha1Vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        self::assertSame('287082', Totp::codeAt($secret, 59));
        self::assertSame('081804', Totp::codeAt($secret, 1111111109));
        self::assertSame('050471', Totp::codeAt($secret, 1111111111));
    }

    public function testGeneratedSecretRoundTripsAndHasExpectedEntropyLength(): void
    {
        $secret = Totp::generateSecret();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        self::assertSame(20, strlen((string) Totp::base32Decode($secret)));
    }

    public function testOtpauthUrlCarriesRequiredTotpParameters(): void
    {
        $url = Totp::otpauthUrl('JBSWY3DPEHPK3PXP', 'SandAdmin', 'admin@example.com');

        self::assertStringStartsWith('otpauth://totp/SandAdmin%3Aadmin%40example.com?', $url);
        self::assertStringContainsString('secret=JBSWY3DPEHPK3PXP', $url);
        self::assertStringContainsString('issuer=SandAdmin', $url);
        self::assertStringContainsString('algorithm=SHA1', $url);
        self::assertStringContainsString('digits=6', $url);
        self::assertStringContainsString('period=30', $url);
    }

    public function testMatchingCounterAcceptsAdjacentWindowAndRejectsShape(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $timestamp = 1111111109;
        $nextCounterCode = Totp::codeAt($secret, $timestamp + 30);

        self::assertSame(intdiv($timestamp, 30) + 1, Totp::matchingCounter($secret, $nextCounterCode, $timestamp));
        self::assertNull(Totp::matchingCounter($secret, '12x456', $timestamp));
        self::assertNull(Totp::matchingCounter($secret, '000000', $timestamp));
    }
}
