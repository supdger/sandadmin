<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Auth\ResetToken;

final class ResetTokenTest extends TestCase
{
    public function testGeneratedTokenIsHighEntropyHex(): void
    {
        $first = ResetToken::generate();
        $second = ResetToken::generate();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first->plainText);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $second->plainText);
        self::assertNotSame($first->plainText, $second->plainText);
        self::assertSame(hash('sha256', $first->plainText), $first->hash());
    }

    public function testRejectsMalformedPlainText(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ResetToken::fromPlainText('not-a-token');
    }
}
