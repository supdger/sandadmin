<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Resilience;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Resilience\CircuitPermit;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitSnapshot;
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
            $snapshot = $this->complete($backend, $policy, false, 20);
            self::assertSame(CircuitState::Closed, $snapshot->state);
        }
        $snapshot = $this->complete($backend, $policy, false, 20);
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
        self::assertInstanceOf(CircuitPermit::class, $first->permit);
        self::assertInstanceOf(CircuitPermit::class, $second->permit);
        self::assertNotSame($first->permit->id, $second->permit->id);

        $snapshot = $backend->complete('mailer', $policy, true, 20, $first->permit);
        self::assertSame(CircuitState::HalfOpen, $snapshot->state);
        $snapshot = $backend->complete('mailer', $policy, true, 20, $second->permit);
        self::assertSame(CircuitState::Closed, $snapshot->state);
        self::assertSame(0, $snapshot->totalCalls);
    }

    public function testDuplicateOrLateProbePermitCannotAdvanceState(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $this->complete($backend, $policy, false, 20);
        }
        $now += 1000;
        $first = $backend->acquire('mailer', $policy);
        $second = $backend->acquire('mailer', $policy);
        self::assertInstanceOf(CircuitPermit::class, $first->permit);
        self::assertInstanceOf(CircuitPermit::class, $second->permit);

        $backend->complete('mailer', $policy, true, 20, $first->permit);
        $duplicate = $backend->complete('mailer', $policy, true, 20, $first->permit);
        self::assertSame(CircuitState::HalfOpen, $duplicate->state);

        $expired = $second->permit->expiresAtMs + 1;
        $now = $expired;
        // 到期只是释放新的半开名额；同代在途结果回来仍要入账。
        $late = $backend->complete('mailer', $policy, true, 20, $second->permit);
        self::assertSame(CircuitState::Closed, $late->state);
        self::assertTrue($backend->acquire('mailer', $policy)->allowed);
    }

    public function testExpiredInFlightProbeFailureStillReopensSameGeneration(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $this->complete($backend, $policy, false, 20);
        }
        $now += 1000;
        $first = $backend->acquire('mailer', $policy);
        $second = $backend->acquire('mailer', $policy);
        self::assertInstanceOf(CircuitPermit::class, $first->permit);
        self::assertInstanceOf(CircuitPermit::class, $second->permit);

        $now = $first->permit->expiresAtMs + 1;
        $replacement = $backend->acquire('mailer', $policy);
        self::assertTrue($replacement->allowed, '到期许可只应释放半开名额');
        $snapshot = $backend->complete('mailer', $policy, false, 20, $first->permit);

        self::assertSame(CircuitState::Open, $snapshot->state, '同代在途失败不能因为许可到期被丢弃');
    }

    public function testLateProbeFailureReopensEvenAfterProbeQuotaClosed(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $this->complete($backend, $policy, false, 20);
        }
        $now += 1000;
        $first = $backend->acquire('mailer', $policy);
        $second = $backend->acquire('mailer', $policy);
        self::assertInstanceOf(CircuitPermit::class, $first->permit);
        self::assertInstanceOf(CircuitPermit::class, $second->permit);
        $backend->complete('mailer', $policy, true, 20, $second->permit);

        $now = $first->permit->expiresAtMs + 1;
        $replacement = $backend->acquire('mailer', $policy);
        self::assertInstanceOf(CircuitPermit::class, $replacement->permit);
        $closed = $backend->complete('mailer', $policy, true, 20, $replacement->permit);
        self::assertSame(CircuitState::Closed, $closed->state);

        $lateFailure = $backend->complete('mailer', $policy, false, 20, $first->permit);
        self::assertSame(CircuitState::Open, $lateFailure->state, '关闭不能丢弃同代已在下游飞行的探测失败');
    }

    public function testFailedOrSlowProbeReopensImmediately(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $this->complete($backend, $policy, false, 20);
        }
        $now += 1000;
        $gate = $backend->acquire('mailer', $policy);
        self::assertTrue($gate->probe);
        self::assertInstanceOf(CircuitPermit::class, $gate->permit);

        $snapshot = $backend->complete('mailer', $policy, true, 150, $gate->permit);
        self::assertSame(CircuitState::Open, $snapshot->state);
        self::assertSame(1000, $snapshot->retryAfterMs);
    }

    public function testCrossGenerationLateResultIsIgnored(): void
    {
        $now = 100000;
        $backend = new MemoryCircuitBackend(static function () use (&$now): int {
            return $now;
        });
        $policy = $this->policy();
        for ($index = 0; $index < 4; $index++) {
            $this->complete($backend, $policy, false, 20);
        }
        $now += 1000;
        $first = $backend->acquire('mailer', $policy);
        $second = $backend->acquire('mailer', $policy);
        self::assertInstanceOf(CircuitPermit::class, $first->permit);
        self::assertInstanceOf(CircuitPermit::class, $second->permit);
        $backend->complete('mailer', $policy, false, 20, $first->permit);

        $now += 1000;
        $next = $backend->acquire('mailer', $policy);
        self::assertInstanceOf(CircuitPermit::class, $next->permit);
        $stale = $backend->complete('mailer', $policy, true, 20, $second->permit);
        self::assertSame(CircuitState::HalfOpen, $stale->state);
        $closed = $backend->complete('mailer', $policy, true, 20, $next->permit);
        self::assertSame(CircuitState::HalfOpen, $closed->state);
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
            $snapshot = $this->complete($backend, $policy, true, 150, 'search');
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
            $this->complete($backend, $policy, false, 20);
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

    public function testDuplicateClosedPermitCannotWriteWindowTwice(): void
    {
        $backend = new MemoryCircuitBackend();
        $policy = $this->policy();
        $gate = $backend->acquire('closed-once', $policy);
        self::assertTrue($gate->allowed);
        self::assertInstanceOf(CircuitPermit::class, $gate->permit);

        $backend->complete('closed-once', $policy, false, 20, $gate->permit);
        $snapshot = $backend->complete('closed-once', $policy, false, 20, $gate->permit);

        self::assertSame(1, $snapshot->totalCalls);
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

    private function complete(
        MemoryCircuitBackend $backend,
        CircuitPolicy $policy,
        bool $success,
        int $durationMs,
        string $name = 'mailer',
    ): CircuitSnapshot {
        $gate = $backend->acquire($name, $policy);
        self::assertTrue($gate->allowed);
        self::assertInstanceOf(CircuitPermit::class, $gate->permit);

        return $backend->complete($name, $policy, $success, $durationMs, $gate->permit);
    }
}
