<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\RateAlgorithm;
use Sandadmin\Domain\Security\RateBucket;
use Sandadmin\Domain\Security\RateDimension;
use Sandadmin\Domain\Security\RateEngine;
use Sandadmin\Domain\Security\RateRule;
use Sandadmin\Infra\Security\MemoryRateBackend;

final class RateEngineTest extends TestCase
{
    public function testDimensionQuotasAreIndependent(): void
    {
        $now = 100000;
        $backend = new MemoryRateBackend(static function () use (&$now): int {
            return $now;
        });
        $engine = new RateEngine($backend);
        $ipRule = new RateRule('ip', RateDimension::Ip, RateAlgorithm::SlidingWindow, 1, 60);
        $keyRule = new RateRule('key', RateDimension::ApiKey, RateAlgorithm::SlidingWindow, 1, 60);

        $first = $engine->consume([
            new RateBucket($ipRule, '203.0.113.8', 'global'),
            new RateBucket($keyRule, 'token-a', 'global'),
        ]);
        self::assertTrue($first->allowed);

        $second = $engine->consume([
            new RateBucket($ipRule, '203.0.113.8', 'global'),
            new RateBucket($keyRule, 'token-b', 'global'),
        ]);
        self::assertFalse($second->allowed);
        self::assertSame(RateDimension::Ip, $second->rule->dimension);

        $third = $engine->consume([
            new RateBucket($ipRule, '203.0.113.9', 'global'),
            new RateBucket($keyRule, 'token-b', 'global'),
        ]);
        self::assertTrue($third->allowed);
    }

    public function testEmptyBucketsAreRejected(): void
    {
        $engine = new RateEngine(new MemoryRateBackend());

        $this->expectException(\InvalidArgumentException::class);
        $engine->consume([]);
    }
}
