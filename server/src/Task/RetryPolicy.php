<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

/**
 * 统一失败重试策略：指数退避、上限封顶、双向百分比抖动。
 * attempt 从 1 开始；抖动整数按万分之一注入，测试可完全确定。
 */
final readonly class RetryPolicy
{
    public function __construct(
        public int $baseSeconds,
        public int $maxSeconds,
        public int $jitterBasisPoints,
    ) {
        if ($this->baseSeconds < 1 || $this->baseSeconds > 3600) {
            throw new InvalidTaskException('重试基础秒数超出范围');
        }
        if ($this->maxSeconds < $this->baseSeconds || $this->maxSeconds > 86400) {
            throw new InvalidTaskException('重试上限秒数超出范围');
        }
        if ($this->jitterBasisPoints < 0 || $this->jitterBasisPoints > 10000) {
            throw new InvalidTaskException('重试抖动比例超出范围');
        }
    }

    /**
     * 计算第 attempt 次失败后的等待秒数；jitter 为空时使用安全随机数。
     */
    public function delaySeconds(int $attempt, ?int $jitter = null): int
    {
        if ($attempt < 1) {
            throw new InvalidTaskException('重试次数必须从 1 开始');
        }
        $exponent = min(20, $attempt - 1);
        $delay = min($this->maxSeconds, $this->baseSeconds * (2 ** $exponent));
        if ($this->jitterBasisPoints === 0) {
            return $delay;
        }
        $spread = intdiv($delay * $this->jitterBasisPoints, 10000);
        if ($spread < 1) {
            return $delay;
        }
        $offset = $jitter ?? random_int(-$spread, $spread);
        $offset = max(-$spread, min($spread, $offset));

        return max(1, $delay + $offset);
    }
}
