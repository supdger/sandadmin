<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Resilience;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitState;
use Sandadmin\Infra\Resilience\MemoryCircuitBackend;

final class MemoryCircuitBackendTest extends TestCase
{
    private function policy(): CircuitPolicy
    {
        return new CircuitPolicy(50, 50, 100, 4, 10, 1000, 2);
    }

    public function testClosedOpensOnFailureRateThenHalfOpenProbesClose(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();

        for ($index = 0; $index < 3; $index++) {
            self::assertTrue($backend->acquire('mailer', $policy)->allowed);
            $snapshot = $backend->complete('mailer', $policy, false, 20, false);
            self::assertSame(CircuitState::Closed, $snapshot->state);
        }
        self::assertTrue($backend->acquire('mailer', $policy)->allowed);
        $snapshot = $backend->complete('mailer', $policy, false, 20, false);
        self::assertSame(CircuitState::Open, $snapshot->state);
        self::assertSame(100.0, $snapshot->failureRate);

        $gate = $backend->acquire('mailer', $policy);
        self::assertFalse($gate->allowed);
        self::assertSame(1000, $gate->retryAfterMs);

        $now += 1000;
        $first = $backend->acquire('mailer', $policy);
        $second = $backend->acquire('mailer', $policy);
        $third = $backend->acquire('mailer', $policy);
        self::assertTrue($first->allowed);
        self::assertTrue($second->allowed);
        self::assertTrue($first->probe);
        self::assertFalse($third->allowed);
        self::assertSame(CircuitState::HalfOpen, $third->state);

        $snapshot = $backend->complete('mailer', $policy, true, 20, true);
        self::assertSame(CircuitState::HalfOpen, $snapshot->state);
        $snapshot = $backend->complete('mailer', $policy, true, 20, true);
        self::assertSame(CircuitState::Closed, $snapshot->state);
        self::assertSame(0, $snapshot->totalCalls);
    }

    public function testFailedOrSlowProbeReopensImmediately(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $backend->acquire('mailer', $policy);
            $backend->complete('mailer', $policy, false, 20, false);
        }
        $now += 1000;
        self::assertTrue($backend->acquire('mailer', $policy)->probe);

        $snapshot = $backend->complete('mailer', $policy, true, 150, true);
        self::assertSame(CircuitState::Open, $snapshot->state);
        self::assertSame(1000, $snapshot->retryAfterMs);
    }

    public function testSlowCallRateCanOpenWithoutFailures(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();

        $snapshot = null;
        for ($index = 0; $index < 4; $index++) {
            $backend->acquire('search', $policy);
            $snapshot = $backend->complete('search', $policy, true, 150, false);
        }

        self::assertSame(CircuitState::Open, $snapshot->state);
        self::assertSame(0, $snapshot->failedCalls);
        self::assertSame(100.0, $snapshot->slowRate);
    }

    public function testInterruptedHalfOpenProbeLeaseExpires(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $backend->acquire('mailer', $policy);
            $backend->complete('mailer', $policy, false, 20, false);
        }
        $now += 1000;
        $backend->acquire('mailer', $policy);
        $backend->acquire('mailer', $policy);
        self::assertFalse($backend->acquire('mailer', $policy)->allowed);

        $now += 1001;
        $gate = $backend->acquire('mailer', $policy);

        self::assertTrue($gate->allowed);
        self::assertTrue($gate->probe);
    }

    public function testIdleAndOverflowEntriesAreEvicted(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        }, 2, 30);
        $policy = $this->policy();
        $backend->acquire('a', $policy);
        $now++;
        $backend->acquire('b', $policy);
        $now++;
        $backend->acquire('c', $policy);
        self::assertSame(2, $backend->entries());

        $now += 31000;
        self::assertSame(2, $backend->prune());
        self::assertSame(0, $backend->entries());
    }
}
