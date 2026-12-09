<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 一次配额预留凭据；settle/release 都必须凭同一张 lease，防跨请求串账。 */
final readonly class AiQuotaLease
{
    public function __construct(
        public string $leaseId,
        public int $orgId,
        public string $period,
        public int $reservedTokens,
        public int $reservedCostMicros,
    ) {
        if ($leaseId === '' || $orgId < 1 || $reservedTokens < 0 || $reservedCostMicros < 0) {
            throw new \InvalidArgumentException('AI 配额预留凭据非法');
        }
        if (preg_match('/^\d{4}-\d{2}$/', $period) !== 1) {
            throw new \InvalidArgumentException('AI 配额周期必须是 YYYY-MM');
        }
    }
}
