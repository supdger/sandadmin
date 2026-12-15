<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\RateAlgorithm;
use Sandadmin\Domain\Security\RateDimension;
use Sandadmin\Domain\Security\RateRule;
use Sandadmin\Infra\Security\RedisRateBackend;

final class RedisRateBackendTest extends TestCase
{
    public function testSlidingScriptIsAtomicAndKeyIsHashed(): void
    {
        $seen = [];
        $backend = new RedisRateBackend(static function (string $script, string $key, string $payload) use (&$seen): array {
            $seen[] = [$script, $key, $payload];

            return [1, 7, 0, 3600];
        }, 'test:quota:', static fn (): int => 100000);
        $rule = new RateRule('ip', RateDimension::Ip, RateAlgorithm::SlidingWindow, 10, 60);

        $outcome = $backend->consume('raw-subject', $rule);

        self::assertTrue($outcome->allowed);
        self::assertSame(7, $outcome->remaining);
        self::assertCount(1, $seen);
        self::assertStringContainsString('ZREMRANGEBYSCORE', $seen[0][0]);
        self::assertStringContainsString('PEXPIRE', $seen[0][0]);
        self::assertStringStartsWith('test:quota:', $seen[0][1]);
        self::assertStringNotContainsString('raw-subject', $seen[0][1]);
        $payload = json_decode($seen[0][2], true);
        self::assertSame([100000, 60000, 10, 1], $payload);
    }

    public function testTokenScriptUsesContinuousRefill(): void
    {
        $seen = [];
        $backend = new RedisRateBackend(static function (string $script, string $key, string $payload) use (&$seen): array {
            $seen[] = [$script, $payload];

            return [0, 0, 3, 120];
        });
        $rule = new RateRule('key', RateDimension::ApiKey, RateAlgorithm::TokenBucket, 2, 10);

        $outcome = $backend->consume('bucket', $rule);

        self::assertFalse($outcome->allowed);
        self::assertSame(3, $outcome->retryAfterSeconds);
        self::assertStringContainsString('HMGET', $seen[0][0]);
        self::assertStringContainsString('capacity / window', $seen[0][0]);
    }

    public function testMalformedReplyMeansBackendFailure(): void
    {
        $backend = new RedisRateBackend(static fn (): array => [1]);
        $rule = new RateRule('ip', RateDimension::Ip, RateAlgorithm::SlidingWindow, 1, 1);

        $this->expectException(\RuntimeException::class);
        $backend->consume('bucket', $rule);
    }
}
