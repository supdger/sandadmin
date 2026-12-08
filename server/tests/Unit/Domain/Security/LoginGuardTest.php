<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Domain\Security\LoginGuard;
use Sandadmin\Infra\Security\MemoryGuardStore;

final class LoginGuardTest extends TestCase
{
    public function testFailuresCoolDownThenPairLocksAndExpires(): void
    {
        $now = 1000;
        $guard = new LoginGuard(
            new MemoryGuardStore(static function () use (&$now): int {
                return $now;
            }),
            new GuardPolicy(3, 4, 10, 40, 100, 60),
            static function () use (&$now): int {
                return $now;
            },
        );

        self::assertTrue($guard->recordFailure('admin', '203.0.113.1')->allowed);
        self::assertTrue($guard->recordFailure('admin', '203.0.113.1')->allowed);
        $cooling = $guard->recordFailure('admin', '203.0.113.1');
        self::assertFalse($cooling->allowed);
        self::assertSame(GuardPhase::Cooling, $cooling->phase);
        self::assertSame(10, $cooling->retryAfterSeconds);
        self::assertFalse($guard->inspect('admin', '203.0.113.1')->allowed);

        $now += 10;
        self::assertTrue($guard->inspect('admin', '203.0.113.1')->allowed);
        $locked = $guard->recordFailure('admin', '203.0.113.1');
        self::assertFalse($locked->allowed);
        self::assertSame(GuardPhase::Locked, $locked->phase);
        self::assertSame(100, $locked->retryAfterSeconds);

        $now += 20;
        self::assertTrue($guard->inspect('admin', '203.0.113.2')->allowed);
        self::assertFalse($guard->inspect('admin', '203.0.113.1')->allowed);
        $now += 80;
        self::assertTrue($guard->inspect('admin', '203.0.113.1')->allowed);
    }

    public function testMergedCountWithoutDeadlineStillAppliesCooldown(): void
    {
        $now = 1001;
        $store = new MemoryGuardStore(static function () use (&$now): int {
            return $now;
        });
        $guard = new LoginGuard(
            $store,
            new GuardPolicy(3, 5, 10, 40, 100, 3600),
            static function () use (&$now): int {
                return $now;
            },
        );
        $subject = hash('sha256', 'login-guard|pair|admin|203.0.113.1');
        $store->save('pair', $subject, new GuardSubject(3, 1000, 1000, 0, GuardPhase::Clear), 2000);

        $decision = $guard->inspect('admin', '203.0.113.1');

        self::assertFalse($decision->allowed);
        self::assertSame(GuardPhase::Cooling, $decision->phase);
        self::assertSame(9, $decision->retryAfterSeconds);
    }

    public function testBackoffGrowsExponentiallyAndStopsAtCap(): void
    {
        $now = 1000;
        $guard = new LoginGuard(
            new MemoryGuardStore(static function () use (&$now): int {
                return $now;
            }),
            new GuardPolicy(2, 99, 10, 25, 100, 3600),
            static function () use (&$now): int {
                return $now;
            },
        );

        $guard->recordFailure('admin', '203.0.113.1');
        self::assertSame(10, $guard->recordFailure('admin', '203.0.113.1')->retryAfterSeconds);
        $now += 10;
        self::assertSame(20, $guard->recordFailure('admin', '203.0.113.1')->retryAfterSeconds);
        $now += 20;
        self::assertSame(25, $guard->recordFailure('admin', '203.0.113.1')->retryAfterSeconds);
    }

    public function testSuccessClearsAccountAndPairButKeepsIpDecay(): void
    {
        $now = 1000;
        $store = new MemoryGuardStore(static function () use (&$now): int {
            return $now;
        });
        $guard = new LoginGuard(
            $store,
            new GuardPolicy(3, 4, 10, 40, 100, 60),
            static function () use (&$now): int {
                return $now;
            },
        );

        $guard->recordFailure('admin', '203.0.113.1');
        self::assertSame(3, $store->entries());
        $guard->recordSuccess('admin', '203.0.113.1');

        self::assertSame(1, $store->entries());
    }
}
