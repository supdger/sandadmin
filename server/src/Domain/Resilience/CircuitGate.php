<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/** 调用前闸门结果；allowed 时必须携带唯一许可，probe 表示占用半开探测名额。 */
final readonly class CircuitGate
{
    public function __construct(
        public bool $allowed,
        public CircuitState $state,
        public int $retryAfterMs,
        public bool $probe,
        public ?CircuitPermit $permit,
    ) {
        if ($retryAfterMs < 0) {
            throw new \InvalidArgumentException('熔断等待时间不能为负数');
        }
        if ($this->allowed && !$this->permit instanceof CircuitPermit) {
            throw new \InvalidArgumentException('熔断放行必须携带许可');
        }
        if (!$this->allowed && $this->permit instanceof CircuitPermit) {
            throw new \InvalidArgumentException('熔断拒绝不能携带许可');
        }
    }
}
