<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\RateAlgorithm;
use Sandadmin\Domain\Security\RateDimension;
use Sandadmin\Domain\Security\RateRule;
use Sandadmin\Infra\Security\MemoryRateBackend;

final class MemoryRateBackendTest extends TestCase
{
    public function testSlidingWindowRejectsBurstAtBoundary(): void
    {
        $now = 100000;
        $backend = new MemoryRateBackend(static function () use (&$now): int {
            return $now;
        });
        $rule = new RateRule('ip-minute', RateDimension::Ip, RateAlgorithm::SlidingWindow, 2, 10);

        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
        $now += 9999;
        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
        $limited = $backend->consume('ip-a', $rule);
        self::assertFalse($limited->allowed);
        self::assertSame(1, $limited->retryAfterSeconds);

        $now += 1;
        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
        $limited = $backend->consume('ip-a', $rule);
        self::assertFalse($limited->allowed);
    }

    public function testTokenBucketRefillsSmoothly(): void
    {
        $now = 100000;
        $backend = new MemoryRateBackend(static function () use (&$now): int {
            return $now;
        });
        $rule = new RateRule('api-minute', RateDimension::ApiKey, RateAlgorithm::TokenBucket, 2, 10);

        self::assertTrue($backend->consume('key', $rule)->allowed);
        self::assertTrue($backend->consume('key', $rule)->allowed);
        self::assertFalse($backend->consume('key', $rule)->allowed);

        $now += 4999;
        self::assertFalse($backend->consume('key', $rule)->allowed);
        $now += 1;
        $decision = $backend->consume('key', $rule);
        self::assertTrue($decision->allowed);
        self::assertSame(0, $decision->remaining);
    }

    public function testRejectedRequestDoesNotConsumeToken(): void
    {
        $now = 100000;
        $backend = new MemoryRateBackend(static function () use (&$now): int {
            return $now;
        });
        $rule = new RateRule('ip-minute', RateDimension::Ip, RateAlgorithm::TokenBucket, 1, 10);

        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
        self::assertFalse($backend->consume('ip-a', $rule)->allowed);
        $now += 10000;
        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
    }

    public function testIdleEntriesExpire(): void
    {
        $now = 100000;
        $backend = new MemoryRateBackend(static function () use (&$now): int {
            return $now;
        }, 10, 30);
        $rule = new RateRule('ip-minute', RateDimension::Ip, RateAlgorithm::SlidingWindow, 1, 10);

        $backend->consume('ip-a', $rule);
        $backend->consume('ip-b', $rule);
        $now += 31000;

        self::assertSame(2, $backend->prune());
    }

    public function testOldestEntryIsEvictedBeyondLimit(): void
    {
        $now = 100000;
        $backend = new MemoryRateBackend(static function () use (&$now): int {
            return $now;
        }, 2, 3600);
        $rule = new RateRule('ip-minute', RateDimension::Ip, RateAlgorithm::SlidingWindow, 1, 60);

        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
        $now += 1;
        self::assertTrue($backend->consume('ip-b', $rule)->allowed);
        $now += 1;
        self::assertTrue($backend->consume('ip-c', $rule)->allowed);

        self::assertFalse($backend->consume('ip-b', $rule)->allowed);
        self::assertTrue($backend->consume('ip-a', $rule)->allowed);
    }
}
