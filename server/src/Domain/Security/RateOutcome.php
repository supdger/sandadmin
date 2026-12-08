<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 单个配额桶消费后的结果；resetEpochSeconds 是配额重新补满或窗口完全清空的时间点。 */
final readonly class RateOutcome
{
    public function __construct(
        public bool $allowed,
        public RateRule $rule,
        public int $remaining,
        public int $retryAfterSeconds,
        public int $resetEpochSeconds,
    ) {
        if ($this->remaining < 0 || $this->retryAfterSeconds < 0 || $this->resetEpochSeconds < 0) {
            throw new \InvalidArgumentException('限流结果不能含负数');
        }
    }

    public function pressure(): float
    {
        return $this->remaining / $this->rule->limit;
    }
}
