<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 防爆破入口判定；retryAfterSeconds 为 0 表示无需等待。 */
final readonly class GuardDecision
{
    public function __construct(
        public bool $allowed,
        public GuardPhase $phase,
        public int $retryAfterSeconds,
        public int $failures,
    ) {
        if ($retryAfterSeconds < 0 || $failures < 0) {
            throw new \InvalidArgumentException('防爆破判定不能含负数');
        }
    }
}
