<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/**
 * 熔断状态后端契约。acquire 与 complete 必须原子更新状态；complete 只接受
 * acquire 签发的同代、未过期、未核销许可，重复或迟到结果不得改写窗口。
 * 内存实现用于单进程/测试，分布式实现负责跨 worker 与跨实例共享三态。
 */
interface CircuitBackend
{
    /** @throws \RuntimeException 后端不可用 */
    public function acquire(string $name, CircuitPolicy $policy): CircuitGate;

    /** @throws \RuntimeException 后端不可用 */
    public function complete(string $name, CircuitPolicy $policy, bool $success, int $durationMs, CircuitPermit $permit): CircuitSnapshot;

    /** @throws \RuntimeException 后端不可用 */
    public function snapshot(string $name, CircuitPolicy $policy): CircuitSnapshot;

    /** 清理空闲过期状态，返回删除条数；带 TTL 的分布式后端可返回 0。 */
    public function prune(): int;
}
