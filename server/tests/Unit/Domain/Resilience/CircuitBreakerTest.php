<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Resilience;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Resilience\CircuitBreaker;
use Sandadmin\Domain\Resilience\CircuitOpenException;
use Sandadmin\Domain\Resilience\CircuitPermit;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitState;
use Sandadmin\Infra\Resilience\MemoryCircuitBackend;

final class CircuitBreakerTest extends TestCase
{
    public function testOpenCircuitFailsFastWithoutTouchingDownstream(): void
    {
        $now = 100000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $backend = new MemoryCircuitBackend($clock);
        $breaker = new CircuitBreaker($backend, $clock);
        $policy = new CircuitPolicy(50, 50, 100, 4, 10, 1000, 1);
        for ($index = 0; $index < 4; $index++) {
            $gate = $backend->acquire('mailer', $policy);
            self::assertInstanceOf(CircuitPermit::class, $gate->permit);
            $backend->complete('mailer', $policy, false, 10, $gate->permit);
        }

        $called = false;
        try {
            $breaker->call('mailer', $policy, static function () use (&$called): string {
                $called = true;

                return 'never';
            });
            self::fail('打开态必须快速失败');
        } catch (CircuitOpenException $error) {
            self::assertSame('mailer', $error->circuit);
            self::assertSame(1000, $error->retryAfterMs);
        }
        self::assertFalse($called);
    }

    public function testSuccessfulCallReturnsResultAndFailureKeepsOriginalException(): void
    {
        $now = 100000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $breaker = new CircuitBreaker(new MemoryCircuitBackend($clock), $clock);
        $policy = new CircuitPolicy(50, 50, 100, 4, 10, 1000, 1);

        self::assertSame('ok', $breaker->call('mailer', $policy, static fn (): string => 'ok'));
        self::assertSame(CircuitState::Closed, $breaker->snapshot('mailer', $policy)->state);

        $this->expectException(\InvalidArgumentException::class);
        $breaker->call('mailer', $policy, static function (): never {
            throw new \InvalidArgumentException('downstream failed');
        });
    }
}
