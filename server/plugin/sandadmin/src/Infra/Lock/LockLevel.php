<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 生命周期全局锁顺序级别（L0–L4）。
 * 所有生命周期操作必须严格按 L0 → L1 → L2 → L3 → L4 顺序获取，
 * 释放按逆序执行，禁止反向加锁或跳过前置层级。
 */
enum LockLevel: int
{
    case L0Idempotency = 0;
    case L1SingleFlight = 1;
    case L2LifecycleLease = 2;
    case L3MigrationLock = 3;
    case L4ReleaseSwitch = 4;

    public function label(): string
    {
        return match ($this) {
            self::L0Idempotency => 'L0:idempotency',
            self::L1SingleFlight => 'L1:single_flight',
            self::L2LifecycleLease => 'L2:lifecycle_lease',
            self::L3MigrationLock => 'L3:migration_lock',
            self::L4ReleaseSwitch => 'L4:release_switch',
        };
    }
}
