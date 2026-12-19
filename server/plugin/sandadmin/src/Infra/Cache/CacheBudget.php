<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * DB 兜底预算（每 worker）：令牌桶限速 + 并发槽位。默认每秒 2 次、突发 2、
 * 同时一句查询；部署包络上限 32 次/秒、突发 32、并发 16（含滚动重叠），
 * 配置只能向下收紧。预算不可证实即拒绝该缓存请求，映射 429 RATE_LIMITED。
 */
final class CacheBudget
{
    public const MAX_RATE_PER_SECOND = 32;
    public const MAX_BURST = 32;
    public const MAX_CONCURRENT = 16;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private float $tokens;
    private float $refilledAt;
    private int $active = 0;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     */
    public function __construct(
        ?callable $monotonicClock = null,
        private readonly int $ratePerSecond = 2,
        private readonly int $burst = 2,
        private readonly int $maxConcurrent = 1,
    ) {
        if ($ratePerSecond < 1 || $ratePerSecond > self::MAX_RATE_PER_SECOND) {
            throw new \InvalidArgumentException('兜底速率超出 1-32 次/秒范围');
        }
        if ($burst < 1 || $burst > self::MAX_BURST) {
            throw new \InvalidArgumentException('兜底突发超出 1-32 范围');
        }
        if ($maxConcurrent < 1 || $maxConcurrent > self::MAX_CONCURRENT) {
            throw new \InvalidArgumentException('兜底并发超出 1-16 槽位范围');
        }
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
        $this->tokens = (float) $burst;
        $this->refilledAt = ($this->clock)();
    }

    /**
     * 扣配额：并发槽满或令牌不足返回 null（本次请求必须按 limited 结束）。
     * 返回的计数器由调用方在查询结束后 release()。
     *
     * @return int|null 槽位序号
     */
    public function tryAcquire(): ?int
    {
        if ($this->active >= $this->maxConcurrent) {
            return null;
        }
        $this->refill();
        if ($this->tokens < 1.0) {
            return null;
        }
        $this->tokens -= 1.0;
        $this->active++;

        return $this->active;
    }

    public function release(): void
    {
        if ($this->active > 0) {
            $this->active--;
        }
    }

    public function activeCount(): int
    {
        return $this->active;
    }

    private function refill(): void
    {
        $now = ($this->clock)();
        $elapsed = $now - $this->refilledAt;
        if ($elapsed <= 0.0) {
            return;
        }
        $this->tokens = min((float) $this->burst, $this->tokens + $elapsed * $this->ratePerSecond);
        $this->refilledAt = $now;
    }
}
