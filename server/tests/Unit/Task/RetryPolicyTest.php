<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Task\InvalidTaskException;
use Sandadmin\Task\RetryPolicy;

final class RetryPolicyTest extends TestCase
{
    public function testExponentialBackoffAndCap(): void
    {
        $policy = new RetryPolicy(5, 20, 0);

        self::assertSame(5, $policy->delaySeconds(1));
        self::assertSame(10, $policy->delaySeconds(2));
        self::assertSame(20, $policy->delaySeconds(3));
        self::assertSame(20, $policy->delaySeconds(10));
    }

    public function testDeterministicJitterStaysWithinSpread(): void
    {
        $policy = new RetryPolicy(100, 100, 2000);

        self::assertSame(80, $policy->delaySeconds(1, -20));
        self::assertSame(100, $policy->delaySeconds(1, 0));
        self::assertSame(120, $policy->delaySeconds(1, 20));
    }

    public function testRejectsBadShape(): void
    {
        $this->expectException(InvalidTaskException::class);
        new RetryPolicy(0, 20, 0);
    }
}
