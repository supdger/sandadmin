<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 防爆破状态存储契约。subject 必须先哈希，存储不得保存账号或 IP 原文；
 * 实现需要按 expiresAt 到期淘汰，不能因攻击构造大量键而无限增长。
 */
interface GuardStore
{
    public function load(string $kind, string $subject): GuardSubject;

    public function save(string $kind, string $subject, GuardSubject $state, int $expiresAt): void;

    public function clear(string $kind, string $subject): void;

    /** 清理到期状态，返回删除条数。 */
    public function prune(): int;
}
