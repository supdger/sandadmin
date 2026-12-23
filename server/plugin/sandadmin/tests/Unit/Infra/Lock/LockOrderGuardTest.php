<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\LockLevel;
use Sandadmin\Infra\Lock\LockOrderGuard;
use Sandadmin\Infra\Lock\LockUnavailable;

/**
 * 校验 L0–L4 锁顺序守卫与禁止行为拦截。
 */
final class LockOrderGuardTest extends TestCase
{
    public function testValidFullSequenceSucceeds(): void
    {
        $guard = new LockOrderGuard();
        $guard->enter(LockLevel::L0Idempotency, 'req-1');
        $guard->enter(LockLevel::L1SingleFlight, 'req-1');
        $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->enter(LockLevel::L3MigrationLock, 'db:host');
        $guard->leave(LockLevel::L3MigrationLock, 'db:host');
        $guard->enter(LockLevel::L4ReleaseSwitch, 'rel-1');
        $guard->leave(LockLevel::L4ReleaseSwitch, 'rel-1');
        $guard->leave(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->leave(LockLevel::L1SingleFlight, 'req-1');
        $guard->leave(LockLevel::L0Idempotency, 'req-1');

        self::assertSame([], $guard->heldLevels());
    }

    public function testReverseLockFromMigrationToLeaseRejected(): void
    {
        $guard = new LockOrderGuard(bootstrapMode: true);
        $guard->enter(LockLevel::L3MigrationLock, 'db:host');

        $this->expectException(LockUnavailable::class);
        try {
            $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        } catch (LockUnavailable $error) {
            self::assertSame('order_violation', $error->reason());
            throw $error;
        }
    }

    public function testHostTransactionBlocksMigrationLock(): void
    {
        $guard = new LockOrderGuard();
        $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->markHostTransaction(true);

        $this->expectException(LockUnavailable::class);
        try {
            $guard->enter(LockLevel::L3MigrationLock, 'db:host');
        } catch (LockUnavailable $error) {
            self::assertSame('forbidden_host_tx', $error->reason());
            throw $error;
        }
    }

    public function testHostMigrationBlocksPluginLifecycleCallback(): void
    {
        $guard = new LockOrderGuard();
        $guard->markHostMigration(true);

        $this->expectException(LockUnavailable::class);
        try {
            $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        } catch (LockUnavailable $error) {
            self::assertSame('forbidden_host_callback', $error->reason());
            throw $error;
        }
    }

    public function testCrossConnectionMigrationRequiresLexicographicalOrder(): void
    {
        $guard = new LockOrderGuard();
        $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->enter(LockLevel::L3MigrationLock, 'conn:beta');

        $this->expectException(LockUnavailable::class);
        try {
            $guard->enter(LockLevel::L3MigrationLock, 'conn:alpha');
        } catch (LockUnavailable $error) {
            self::assertSame('target_order_violation', $error->reason());
            throw $error;
        }
    }

    public function testOrderedMultiTargetMigrationSucceeds(): void
    {
        $guard = new LockOrderGuard();
        $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->enter(LockLevel::L3MigrationLock, 'conn:alpha');
        $guard->enter(LockLevel::L3MigrationLock, 'conn:beta');
        $guard->leave(LockLevel::L3MigrationLock, 'conn:beta');
        $guard->leave(LockLevel::L3MigrationLock, 'conn:alpha');
        $guard->leave(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');

        self::assertSame([], $guard->heldLevels());
    }

    public function testReleaseSwitchRequiresMigrationLockReleasedFirst(): void
    {
        $guard = new LockOrderGuard();
        $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->enter(LockLevel::L3MigrationLock, 'db:host');

        $this->expectException(LockUnavailable::class);
        try {
            $guard->enter(LockLevel::L4ReleaseSwitch, 'rel-2');
        } catch (LockUnavailable $error) {
            self::assertSame('order_violation', $error->reason());
            throw $error;
        }
    }

    public function testOutOfOrderReleaseRejected(): void
    {
        $guard = new LockOrderGuard();
        $guard->enter(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        $guard->enter(LockLevel::L3MigrationLock, 'db:host');

        $this->expectException(LockUnavailable::class);
        try {
            $guard->leave(LockLevel::L2LifecycleLease, 'host.plugin.lifecycle');
        } catch (LockUnavailable $error) {
            self::assertSame('release_order_violation', $error->reason());
            throw $error;
        }
    }
}
