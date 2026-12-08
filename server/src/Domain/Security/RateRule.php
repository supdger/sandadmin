<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 一条独立配额。令牌桶把 limit 当容量、把 windowSeconds 当从零补满的时间，
 * 因此补给是连续的，不等到窗口边界才突然恢复。
 */
final readonly class RateRule
{
    public function __construct(
        public string $name,
        public RateDimension $dimension,
        public RateAlgorithm $algorithm,
        public int $limit,
        public int $windowSeconds,
    ) {
        if ($this->name === '') {
            throw new \InvalidArgumentException('限流规则名不能为空');
        }
        if ($this->limit < 1 || $this->windowSeconds < 1) {
            throw new \InvalidArgumentException('限流上限与窗口必须为正数');
        }
    }
}
