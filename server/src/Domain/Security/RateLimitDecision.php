<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 一次固定窗口计数的判定结果；未超限不需要等待。 */
final readonly class RateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public int $retryAfterSeconds,
    ) {
        if ($retryAfterSeconds < 0) {
            throw new \InvalidArgumentException('retryAfterSeconds 不能为负数');
        }
    }
}
