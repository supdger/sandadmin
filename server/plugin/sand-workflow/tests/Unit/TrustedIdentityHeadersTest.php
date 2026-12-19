<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SandWorkflow\Http\TrustedIdentityHeaders;

final class TrustedIdentityHeadersTest extends TestCase
{
    public function testOverwriteRemovesSpoofedIdentityHeadersInAnyCase(): void
    {
        $result = TrustedIdentityHeaders::overwrite([
            'x-org-id' => '999',
            'X-Actor-Id' => '888',
            'X-Request-Id' => 'req-1',
        ], 1, 7);

        self::assertSame('1', $result['X-Org-Id']);
        self::assertSame('7', $result['X-Actor-Id']);
        self::assertSame('req-1', $result['X-Request-Id']);
        self::assertArrayNotHasKey('x-org-id', $result);
        self::assertCount(3, $result);
    }
}
