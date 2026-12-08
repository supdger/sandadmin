<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 多维度限流引擎。各桶独立消费；任一拒绝即拒绝本次请求。
 * 成功时返回剩余配额压力最大的结果，供中间件统一写响应头。
 */
final readonly class RateEngine
{
    public function __construct(private RateBackend $backend)
    {
    }

    /**
     * @param list<RateBucket> $buckets
     * @throws \InvalidArgumentException 桶清单为空
     */
    public function consume(array $buckets, int $cost = 1): RateOutcome
    {
        if ($buckets === []) {
            throw new \InvalidArgumentException('限流桶清单不能为空');
        }
        if ($cost < 1) {
            throw new \InvalidArgumentException('限流成本必须为正数');
        }

        $chosen = null;
        foreach ($buckets as $bucket) {
            $outcome = $this->backend->consume($bucket->storageKey(), $bucket->rule, $cost);
            if (!$outcome->allowed) {
                return $outcome;
            }
            if ($chosen === null || $outcome->pressure() < $chosen->pressure()) {
                $chosen = $outcome;
            }
        }
        return $chosen;
    }
}
