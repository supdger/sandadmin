<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\RecoveryCode;

final class RecoveryCodeTest extends TestCase
{
    public function testGeneratedBatchIsUniqueFormattedAndHighEntropyShaped(): void
    {
        $codes = RecoveryCode::generateBatch();

        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
            self::assertStringNotContainsString('I', $code);
            self::assertStringNotContainsString('O', $code);
            self::assertStringNotContainsString('0', $code);
            self::assertStringNotContainsString('1', $code);
        }
    }

    public function testDigestUsesNormalizedInput(): void
    {
        $plain = 'abcd-efgh-jklm-npqr';
        $normalized = 'ABCDEFGHJKLMNPQR';

        self::assertSame(hash('sha256', $normalized), RecoveryCode::digest($plain));
        self::assertSame(RecoveryCode::digest($plain), RecoveryCode::digest('ABCD EFGH JKLM NPQR'));
    }

    public function testMalformedOrAmbiguousCodeHasNoDigest(): void
    {
        self::assertNull(RecoveryCode::digest('short'));
        self::assertNull(RecoveryCode::digest('IIII-IIII-IIII-IIII'));
        self::assertNull(RecoveryCode::digest('0000-0000-0000-0000'));
    }
}
