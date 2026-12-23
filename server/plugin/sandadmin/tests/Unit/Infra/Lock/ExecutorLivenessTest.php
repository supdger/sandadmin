<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\ExecutorLiveness;
use Sandadmin\Infra\Lock\ExecutorProbe;
use Sandadmin\Infra\Lock\LifecycleLeasePolicy;
use Sandadmin\Infra\Lock\TakeoverDecision;

/**
 * 校验执行器失联判定与接管协议：严禁仅凭心跳过期判定死亡，
 * 必须联合核验旧进程、旧会话、迁移锁、发布记录四项信号。
 */
final class ExecutorLivenessTest extends TestCase
{
    public function testHeartbeatThresholds(): void
    {
        $liveness = new ExecutorLiveness();
        $policy = LifecycleLeasePolicy::defaults();

        self::assertSame(ExecutorLiveness::HEARTBEAT_HEALTHY, $liveness->heartbeatState(4999, $policy));
        self::assertSame(ExecutorLiveness::HEARTBEAT_WARNING, $liveness->heartbeatState(15000, $policy));
        self::assertSame(ExecutorLiveness::HEARTBEAT_STALE, $liveness->heartbeatState(30000, $policy));
    }

    public function testHeartbeatExpiryAloneNeverAllowsTakeover(): void
    {
        $liveness = new ExecutorLiveness();
        $policy = LifecycleLeasePolicy::defaults();
        $probe = new ExecutorProbe(
            ownerId: str_repeat('a', 32),
            fenceToken: 1,
            leaseExpired: false,
            heartbeatAgeMs: 45000,
            processAlive: false,
            sessionActive: false,
            migrationHeld: false,
            releaseInFlight: false,
        );

        $verdict = $liveness->evaluateTakeover($probe, $policy);
        self::assertSame(TakeoverDecision::DenyStillActive, $verdict->decision);
        self::assertTrue($verdict->heartbeatWarning);
        self::assertFalse($verdict->canTakeover());
    }

    public function testActiveSessionOrMigrationLockDeniesTakeover(): void
    {
        $liveness = new ExecutorLiveness();
        $policy = LifecycleLeasePolicy::defaults();
        $probe = new ExecutorProbe(
            ownerId: str_repeat('a', 32),
            fenceToken: 2,
            leaseExpired: true,
            heartbeatAgeMs: 35000,
            processAlive: false,
            sessionActive: true,
            migrationHeld: true,
            releaseInFlight: false,
        );

        $verdict = $liveness->evaluateTakeover($probe, $policy);
        self::assertSame(TakeoverDecision::DenyStillActive, $verdict->decision);
        self::assertContains('db_session_still_active', $verdict->reasons);
        self::assertContains('migration_lock_still_held', $verdict->reasons);
    }

    public function testUnknownSignalOrInFlightReleaseRequiresManualRecovery(): void
    {
        $liveness = new ExecutorLiveness();
        $policy = LifecycleLeasePolicy::defaults();

        $unknownProbe = new ExecutorProbe(
            ownerId: str_repeat('a', 32),
            fenceToken: 3,
            leaseExpired: true,
            heartbeatAgeMs: 35000,
            processAlive: false,
            sessionActive: null,
            migrationHeld: false,
            releaseInFlight: false,
        );
        $unknownVerdict = $liveness->evaluateTakeover($unknownProbe, $policy);
        self::assertSame(TakeoverDecision::ManualRecovery, $unknownVerdict->decision);
        self::assertTrue($unknownVerdict->requiresManualRecovery());

        $flightProbe = new ExecutorProbe(
            ownerId: str_repeat('a', 32),
            fenceToken: 3,
            leaseExpired: true,
            heartbeatAgeMs: 35000,
            processAlive: false,
            sessionActive: false,
            migrationHeld: false,
            releaseInFlight: true,
        );
        $flightVerdict = $liveness->evaluateTakeover($flightProbe, $policy);
        self::assertSame(TakeoverDecision::ManualRecovery, $flightVerdict->decision);
    }

    public function testAllFourSignalsStoppedAllowsTakeover(): void
    {
        $liveness = new ExecutorLiveness();
        $policy = LifecycleLeasePolicy::defaults();
        $probe = new ExecutorProbe(
            ownerId: str_repeat('a', 32),
            fenceToken: 4,
            leaseExpired: true,
            heartbeatAgeMs: 35000,
            processAlive: false,
            sessionActive: false,
            migrationHeld: false,
            releaseInFlight: false,
        );

        $verdict = $liveness->evaluateTakeover($probe, $policy);
        self::assertSame(TakeoverDecision::AllowTakeover, $verdict->decision);
        self::assertTrue($verdict->canTakeover());
        self::assertFalse($verdict->requiresManualRecovery());
    }
}
