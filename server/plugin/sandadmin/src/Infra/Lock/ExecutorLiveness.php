<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 执行器失联与接管判定器。
 * 心跳超 15 秒仅告警，严禁仅凭心跳过期判定死亡；仅当租约过期且旧进程、
 * 旧物理会话、迁移锁、发布记录四项全部确认停止/空闲时才允许接管。
 */
final class ExecutorLiveness
{
    public const HEARTBEAT_HEALTHY = 'healthy';
    public const HEARTBEAT_WARNING = 'warning';
    public const HEARTBEAT_STALE = 'stale';

    public function heartbeatState(int $ageMs, LifecycleLeasePolicy $policy): string
    {
        if ($ageMs < 0) {
            throw new \InvalidArgumentException('心跳间隔不能为负数');
        }
        if ($ageMs >= $policy->ttlMs) {
            return self::HEARTBEAT_STALE;
        }
        if ($ageMs >= $policy->heartbeatWarnMs) {
            return self::HEARTBEAT_WARNING;
        }

        return self::HEARTBEAT_HEALTHY;
    }

    public function evaluateTakeover(ExecutorProbe $probe, LifecycleLeasePolicy $policy): TakeoverVerdict
    {
        $warning = $probe->heartbeatAgeMs >= $policy->heartbeatWarnMs;
        $reasons = [];

        if ($warning) {
            $reasons[] = 'heartbeat_warn_exceeded';
        }

        // 严禁仅凭心跳过期判定死亡：租约未过期时一律拒绝接管
        if (!$probe->leaseExpired) {
            $reasons[] = 'lease_not_expired';

            return new TakeoverVerdict(TakeoverDecision::DenyStillActive, $warning, $reasons);
        }

        // 旧进程、旧物理会话或 L3 迁移锁仍活跃，说明旧执行器仍在运行（如阻塞长 DDL）
        if ($probe->processAlive === true) {
            $reasons[] = 'process_still_alive';
        }
        if ($probe->sessionActive === true) {
            $reasons[] = 'db_session_still_active';
        }
        if ($probe->migrationHeld === true) {
            $reasons[] = 'migration_lock_still_held';
        }
        if (
            $probe->processAlive === true
            || $probe->sessionActive === true
            || $probe->migrationHeld === true
        ) {
            return new TakeoverVerdict(TakeoverDecision::DenyStillActive, $warning, $reasons);
        }

        // 发布激活进行中或任一关键信号未能核实，按 fail-closed 转人工恢复
        if ($probe->releaseInFlight === true) {
            $reasons[] = 'release_activation_in_flight';
        }
        if ($probe->processAlive === null) {
            $reasons[] = 'process_state_unknown';
        }
        if ($probe->sessionActive === null) {
            $reasons[] = 'db_session_state_unknown';
        }
        if ($probe->migrationHeld === null) {
            $reasons[] = 'migration_lock_state_unknown';
        }
        if ($probe->releaseInFlight === null) {
            $reasons[] = 'release_record_unknown';
        }
        if (
            $probe->releaseInFlight === true
            || $probe->processAlive === null
            || $probe->sessionActive === null
            || $probe->migrationHeld === null
            || $probe->releaseInFlight === null
        ) {
            return new TakeoverVerdict(TakeoverDecision::ManualRecovery, $warning, $reasons);
        }

        $reasons[] = 'all_signals_confirmed_stopped';

        return new TakeoverVerdict(TakeoverDecision::AllowTakeover, $warning, $reasons);
    }
}
