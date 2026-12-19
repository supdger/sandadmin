<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiBudget
{
    public function __construct(
        public int $totalContextTokens,
        public int $reserveOutputTokens,
    ) {
        if ($totalContextTokens < 1 || $reserveOutputTokens < 1 || $totalContextTokens <= $reserveOutputTokens) {
            throw new \InvalidArgumentException('上下文预算必须大于输出预留且两者为正数');
        }
    }

    public function inputLimit(): int
    {
        return $this->totalContextTokens - $this->reserveOutputTokens;
    }
}
