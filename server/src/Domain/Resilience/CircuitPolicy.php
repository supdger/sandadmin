<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/** 熔断判定策略；百分比按最近 windowSize 次调用计算。 */
final readonly class CircuitPolicy
{
    public function __construct(
        public int $failurePercent,
        public int $slowPercent,
        public int $slowMs,
        public int $minimumCalls,
        public int $windowSize,
        public int $openMs,
        public int $halfOpenPermits,
    ) {
        if ($failurePercent < 1 || $failurePercent > 100 || $slowPercent < 1 || $slowPercent > 100) {
            throw new \InvalidArgumentException('熔断百分比必须在 1 到 100 之间');
        }
        if ($slowMs < 1 || $minimumCalls < 1 || $windowSize < $minimumCalls || $openMs < 1 || $halfOpenPermits < 1) {
            throw new \InvalidArgumentException('熔断窗口、探测或时长配置不正确');
        }
    }
}
