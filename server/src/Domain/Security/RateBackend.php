<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 限流状态后端契约。实现必须把「读旧状态、按算法判定、写新状态」做成一次原子操作；
 * 分布式实现跨 worker 与跨实例共享，内存实现只适用于单进程或测试。
 */
interface RateBackend
{
    /** @throws \RuntimeException 后端不可用或返回状态损坏 */
    public function consume(string $key, RateRule $rule, int $cost = 1): RateOutcome;

    /** 清理过期状态，返回删除条数；带 TTL 的分布式后端可返回 0。 */
    public function prune(): int;
}
