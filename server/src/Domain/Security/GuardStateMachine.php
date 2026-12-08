<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 防爆破计数窗口与冷却/锁定推进规则。 */
final class GuardStateMachine
{
    private function __construct()
    {
    }

    public static function expired(GuardSubject $state, GuardPolicy $policy, int $now): bool
    {
        return $state->lastFailure > 0
            && $now - $state->lastFailure >= $policy->windowSeconds
            && $state->blockedUntil <= $now;
    }

    public static function failure(GuardSubject $state, GuardPolicy $policy, bool $canLock, int $now): GuardSubject
    {
        if (self::expired($state, $policy, $now)) {
            $state = GuardSubject::empty();
        }
        $first = $state->failures === 0 ? $now : $state->firstFailure;
        $failures = $state->failures + 1;
        [$phase, $blockedUntil] = self::block($failures, $policy, $canLock, $now);

        return new GuardSubject($failures, $first, $now, $blockedUntil, $phase);
    }

    /** @return array{GuardPhase, int} */
    public static function block(int $failures, GuardPolicy $policy, bool $canLock, int $time): array
    {
        if ($canLock && $failures >= $policy->lockThreshold) {
            return [GuardPhase::Locked, $time + $policy->lockSeconds];
        }
        if ($failures >= $policy->failureThreshold) {
            $exponent = min(16, $failures - $policy->failureThreshold);
            $cooldown = min($policy->maxCooldownSeconds, $policy->baseCooldownSeconds * (2 ** $exponent));

            return [GuardPhase::Cooling, $time + $cooldown];
        }

        return [GuardPhase::Clear, 0];
    }
}
