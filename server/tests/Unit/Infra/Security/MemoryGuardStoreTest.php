<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Infra\Security\MemoryGuardStore;

final class MemoryGuardStoreTest extends TestCase
{
    public function testExpiredEntriesArePruned(): void
    {
        $now = 1000;
        $store = new MemoryGuardStore(static function () use (&$now): int {
            return $now;
        });
        $store->save('ip', 'a', GuardSubject::empty(), 1010);
        $store->save('ip', 'b', GuardSubject::empty(), 1030);

        $now = 1011;
        self::assertSame(1, $store->prune());
        self::assertSame(1, $store->entries());
    }

    public function testOldestEntryIsEvictedBeyondLimit(): void
    {
        $now = 1000;
        $store = new MemoryGuardStore(static function () use (&$now): int {
            return $now;
        }, 2);
        $stateA = new GuardSubject(1, $now, $now, 0, GuardPhase::Clear);
        $stateB = new GuardSubject(2, $now, $now, 0, GuardPhase::Clear);
        $store->save('ip', 'a', $stateA, 2000);
        $now++;
        $store->save('ip', 'b', $stateB, 2000);
        $now++;
        $store->save('ip', 'c', $stateB, 2000);

        self::assertSame(2, $store->entries());
        self::assertSame(0, $store->load('ip', 'a')->failures);
        self::assertSame(2, $store->load('ip', 'b')->failures);
    }
}
