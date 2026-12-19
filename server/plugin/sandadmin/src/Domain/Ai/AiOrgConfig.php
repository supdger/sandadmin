<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 组织维度 AI 配置与周期配额；配额为 0 表示该维度不限量。 */
final readonly class AiOrgConfig
{
    public function __construct(
        public int $orgId,
        public bool $enabled,
        public int $totalContextTokens,
        public int $reserveOutputTokens,
        public int $periodTokenQuota,
        public int $costQuotaMicros,
        public string $costCurrency,
    ) {
        if ($orgId < 1) {
            throw new \InvalidArgumentException('组织号必须是正整数');
        }
        if ($totalContextTokens < 1 || $reserveOutputTokens < 1 || $totalContextTokens <= $reserveOutputTokens) {
            throw new \InvalidArgumentException('组织 AI 上下文预算非法');
        }
        if ($periodTokenQuota < 0 || $costQuotaMicros < 0) {
            throw new \InvalidArgumentException('组织 AI 配额不能为负数');
        }
        if (preg_match('/^[A-Z]{3}$/', $costCurrency) !== 1) {
            throw new \InvalidArgumentException('组织 AI 成本币种必须是三位大写代码');
        }
    }

    public function budget(): AiBudget
    {
        return new AiBudget($this->totalContextTokens, $this->reserveOutputTokens);
    }
}
