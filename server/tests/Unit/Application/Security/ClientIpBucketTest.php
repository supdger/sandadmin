<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Security\ClientIpBucket;

final class ClientIpBucketTest extends TestCase
{
    public function testIpv4StaysSingleAddress(): void
    {
        self::assertSame('203.0.113.7', ClientIpBucket::normalize('203.0.113.7'));
    }

    public function testIpv4MappedIpv6BecomesIpv4(): void
    {
        self::assertSame('203.0.113.7', ClientIpBucket::normalize('::ffff:203.0.113.7'));
    }

    public function testIpv6AggregatesTo64(): void
    {
        self::assertSame('2001:db8:abcd:1234::/64', ClientIpBucket::normalize('2001:db8:abcd:1234:1:2:3:4'));
        self::assertSame('2001:db8:abcd:1234::/64', ClientIpBucket::normalize('2001:DB8:ABCD:1234:ffff::1'));
    }

    public function testDifferentIpv6PrefixUsesDifferentBucket(): void
    {
        self::assertNotSame(
            ClientIpBucket::normalize('2001:db8:abcd:1234::1'),
            ClientIpBucket::normalize('2001:db8:abcd:1235::1'),
        );
    }

    public function testInvalidIpUsesUnknownBucket(): void
    {
        self::assertSame('unknown', ClientIpBucket::normalize('not-an-ip'));
        self::assertSame('unknown', ClientIpBucket::normalize(''));
    }
}
