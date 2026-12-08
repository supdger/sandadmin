<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/** 熔断器当前观测快照。 */
final readonly class CircuitSnapshot
{
    public function __construct(
        public CircuitState $state,
        public int $totalCalls,
        public int $failedCalls,
        public int $slowCalls,
        public float $failureRate,
        public float $slowRate,
        public int $retryAfterMs,
    ) {
        if ($totalCalls < 0 || $failedCalls < 0 || $slowCalls < 0 || $retryAfterMs < 0) {
            throw new \InvalidArgumentException('熔断快照不能含负数');
        }
    }
}
