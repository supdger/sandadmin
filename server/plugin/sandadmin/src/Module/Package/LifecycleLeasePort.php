<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * L2 生命周期执行租约端口：封装 DatabaseLeaseLock 或测试替身。
 * 租约被占用时 acquire 返回 null（由执行器转 PLUGIN_BUSY）；
 * 租约丢失时 verify/renew 必须返回 false 或抛 LIFECYCLE_LEASE_LOST。
 */
interface LifecycleLeasePort
{
    public function acquire(int $ttlMs = LifecycleLease::DEFAULT_TTL_MS): ?LifecycleLease;

    public function renew(LifecycleLease $lease): LifecycleLease;

    public function verify(LifecycleLease $lease): bool;

    /**
     * 在受保护数据库写入的同一活跃事务内做 fencing 核验。
     * $transaction 必须由实现方解释为自身后端的事务连接；不符或租约失效即抛 LIFECYCLE_LEASE_LOST。
     */
    public function guard(LifecycleLease $lease, object $transaction): void;

    /**
     * 库外发布动作（装配激活、回退）的 fencing：租约仍归本持有人才执行，执行期间不可被接管。
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    public function fenced(LifecycleLease $lease, \Closure $write): mixed;

    public function release(LifecycleLease $lease): void;
}
