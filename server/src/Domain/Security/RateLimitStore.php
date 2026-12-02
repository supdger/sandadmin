<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 共享固定窗口限流计数端口。实现必须跨 worker、跨实例共享计数，
 * 不得退化为进程内存桶；subject 由调用方先做规范化/命名空间隔离。
 */
interface RateLimitStore
{
    /**
     * 计数一次并返回当前窗口是否仍允许。实现必须原子完成「窗口过期重置 + 计数」。
     * kind 只取 account/device/ip（与 sand_system_auth_throttle 的口径一致）；
     * 存储层不可用时抛异常，放行或拒绝由调用侧按端点安全级别决定。
     */
    public function hit(string $kind, string $subject, int $limit, int $windowSeconds): RateLimitDecision;
}
