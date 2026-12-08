<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/** 调用前闸门结果；probe 表示本次调用占用一个半开探测名额。 */
final readonly class CircuitGate
{
    public function __construct(
        public bool $allowed,
        public CircuitState $state,
        public int $retryAfterMs,
        public bool $probe,
    ) {
        if ($retryAfterMs < 0) {
            throw new \InvalidArgumentException('熔断等待时间不能为负数');
        }
    }
}
