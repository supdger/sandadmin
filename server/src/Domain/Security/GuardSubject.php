<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 单个防爆破主体的持久状态，时间均为 Unix 秒。 */
final readonly class GuardSubject
{
    public function __construct(
        public int $failures,
        public int $firstFailure,
        public int $lastFailure,
        public int $blockedUntil,
        public GuardPhase $phase,
    ) {
        if ($failures < 0 || $firstFailure < 0 || $lastFailure < 0 || $blockedUntil < 0) {
            throw new \InvalidArgumentException('防爆破状态不能含负数时间或次数');
        }
    }

    public static function empty(): self
    {
        return new self(0, 0, 0, 0, GuardPhase::Clear);
    }
}
