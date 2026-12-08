<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ReplicaHeartbeat;
use Sandadmin\Infra\Db\ReplicaSample;

final class ReplicaHeartbeatTest extends TestCase
{
    public function testUnknownAndLagRemoveReplica(): void
    {
        $heartbeat = new ReplicaHeartbeat();
        self::assertSame('unknown', $heartbeat->state());
        self::assertFalse($heartbeat->observe(self::sample(2.0), 10));
        self::assertFalse($heartbeat->observe(self::sample(30.0), 10));
        self::assertSame('removed', $heartbeat->state());
    }

    public function testThreeHealthySamplesRestoreReplica(): void
    {
        $heartbeat = new ReplicaHeartbeat();
        self::assertFalse($heartbeat->observe(self::sample(1.0), 10));
        self::assertFalse($heartbeat->observe(self::sample(1.1), 10));
        self::assertTrue($heartbeat->observe(self::sample(1.2), 10));
        self::assertSame('healthy', $heartbeat->state());
        self::assertFalse($heartbeat->observe(ReplicaSample::unavailable(microtime(true)), 10));
        self::assertSame('removed', $heartbeat->state());
    }

    public function testWrongEpochAndClockJumpAreRejected(): void
    {
        $heartbeat = new ReplicaHeartbeat();
        $sample = self::sample(1.0);
        self::assertFalse($heartbeat->observe(new ReplicaSample(true, true, true, true, false, 2, 2, 100.0, 99.0, microtime(true), 99.8), 10));
        self::assertFalse($heartbeat->observe($sample, 10));
        self::assertFalse($heartbeat->observe(new ReplicaSample(true, true, true, true, true, 2, 2, 99.0, 99.0, microtime(true), 98.8), 10));
        self::assertSame('removed', $heartbeat->state());
    }


    public function testSequenceRegressionRemovesReplica(): void
    {
        $heartbeat = new ReplicaHeartbeat();
        $now = microtime(true);
        $first = new ReplicaSample(true, true, true, true, true, 8, 8, $now, $now, $now, $now);
        $second = new ReplicaSample(true, true, true, true, true, 7, 8, $now + 2, $now + 2, $now + 2, $now + 2);

        self::assertFalse($heartbeat->observe($first, 10));
        self::assertFalse($heartbeat->observe($second, 10));
        self::assertSame('removed', $heartbeat->state());
    }

    private static function sample(float $lag): ReplicaSample
    {
        $now = microtime(true);

        return new ReplicaSample(true, true, true, true, true, 2, 2, $now, $now - $lag, $now, $now - 0.2);
    }
}
