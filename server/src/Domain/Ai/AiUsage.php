<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** Token 与成本计量；costMicros 是 currency 的百万分之一，避免浮点金额。 */
final readonly class AiUsage
{
    public function __construct(
        public int $promptTokens,
        public int $completionTokens,
        public int $costMicros = 0,
        public string $currency = 'USD',
    ) {
        if ($promptTokens < 0 || $completionTokens < 0 || $costMicros < 0) {
            throw new \InvalidArgumentException('AI 用量与成本不能为负数');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('成本币种必须是三位大写代码');
        }
    }

    public function totalTokens(): int
    {
        return $this->promptTokens + $this->completionTokens;
    }

    public function withCost(int $costMicros): self
    {
        return new self($this->promptTokens, $this->completionTokens, $costMicros, $this->currency);
    }
}
