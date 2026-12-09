<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Infra\Security\MemoryGuardStore;

final class MemoryGuardStoreTest extends TestCase
{
    public function testExpiredEntriesArePruned(): void
    {
        $now = 1000;
        $store = new MemoryGuardStore(static function () use (&$now): int {
            return $now;
        });
        $policy = new GuardPolicy(5, 10, 10, 40, 100, 60);
        $store->recordFailure('ip', 'a', $policy, false, 1000, 1010);
        $store->recordFailure('ip', 'b', $policy, false, 1000, 1030);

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
        $policy = new GuardPolicy(5, 10, 10, 40, 100, 60);
        $store->recordFailure('ip', 'a', $policy, false, $now, 2000);
        $now++;
        $store->recordFailure('ip', 'b', $policy, false, $now, 2000);
        $now++;
        $store->recordFailure('ip', 'c', $policy, false, $now, 2000);

        self::assertSame(2, $store->entries());
        self::assertSame(0, $store->load('ip', 'a')->failures);
        self::assertSame(1, $store->load('ip', 'b')->failures);
        self::assertSame(1, $store->load('ip', 'c')->failures);
    }
}
