<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Security\RedisLimitStore;

final class RedisLimitStoreTest extends TestCase
{
    public function testHitIncrementsSharedKeyAndAllowsWithinLimit(): void
    {
        $seen = [];
        $store = new RedisLimitStore(static function (string $script, int $keys, string $key, string $window) use (&$seen): array {
            $seen[] = [$script, $keys, $key, $window];

            return [1, 60000];
        }, 'test:rate:');

        $decision = $store->hit('ip', 'login|ip:203.0.113.7', 10, 60);

        self::assertTrue($decision->allowed);
        self::assertSame(0, $decision->retryAfterSeconds);
        self::assertCount(1, $seen);
        self::assertSame(1, $seen[0][1]);
        self::assertSame('60', $seen[0][3]);
        self::assertStringContainsString('INCR', $seen[0][0]);
        self::assertStringContainsString('EXPIRE', $seen[0][0]);
        self::assertStringContainsString('PTTL', $seen[0][0]);
        self::assertStringStartsWith('test:rate:ip:', $seen[0][2]);
        self::assertStringNotContainsString('203.0.113.7', $seen[0][2]);
    }

    public function testHitBeyondLimitReturnsTtlAsRetryAfter(): void
    {
        $store = new RedisLimitStore(static fn (): array => [11, 42000]);

        $decision = $store->hit('ip', 'login|ip:203.0.113.7', 10, 60);

        self::assertFalse($decision->allowed);
        self::assertSame(42, $decision->retryAfterSeconds);
    }

    public function testMissingTtlMeansStoreFailure(): void
    {
        $store = new RedisLimitStore(static fn (): array => [1, -1]);

        $this->expectException(\RuntimeException::class);
        $store->hit('ip', 'subject', 10, 60);
    }
}
