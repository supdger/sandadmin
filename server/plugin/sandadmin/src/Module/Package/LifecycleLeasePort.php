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

    public function release(LifecycleLease $lease): void;
}
