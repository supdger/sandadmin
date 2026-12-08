<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 防爆破策略：软冷却按失败次数指数退避，硬锁定只作用于账号与 IP 的组合。 */
final readonly class GuardPolicy
{
    public function __construct(
        public int $failureThreshold,
        public int $lockThreshold,
        public int $baseCooldownSeconds,
        public int $maxCooldownSeconds,
        public int $lockSeconds,
        public int $windowSeconds,
    ) {
        if ($failureThreshold < 1 || $lockThreshold < $failureThreshold) {
            throw new \InvalidArgumentException('防爆破阈值配置不正确');
        }
        if ($baseCooldownSeconds < 1 || $maxCooldownSeconds < $baseCooldownSeconds || $lockSeconds < 1 || $windowSeconds < 1) {
            throw new \InvalidArgumentException('防爆破时长配置不正确');
        }
    }
}
