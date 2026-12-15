<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 防爆破状态存储契约。subject 必须先哈希，存储不得保存账号或 IP 原文；
 * recordFailure 必须在存储层一次原子完成「读当前窗口、递增、推进冷却/锁定」，
 * 调用方不得先读后写或用较大值覆盖并发计数。实现需要按 expiresAt 到期淘汰。
 */
interface GuardStore
{
    public function load(string $kind, string $subject): GuardSubject;

    /** 原子递增一次失败并返回推进后的状态。 */
    public function recordFailure(
        string $kind,
        string $subject,
        GuardPolicy $policy,
        bool $canLock,
        int $now,
        int $expiresAt,
    ): GuardSubject;

    public function clear(string $kind, string $subject): void;

    /** 清理到期状态，返回删除条数。 */
    public function prune(): int;
}
