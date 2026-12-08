<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/**
 * Redis 权限版本缓存契约。缓存只是旁路，永远不是权威：
 * 写入必须单调不回退，失效由同事务 outbox 触发；读取失败按无缓存处理并回源，
 * 权限判定故障仍由权威读取方 fail-closed。
 */
interface AuthzVersionCache
{
    public function readVersion(int $userId): ?int;

    /** 只有新版本号不小于已存版本时才写入；实现需用原子脚本避免并发回退。 */
    public function storeIfNewer(int $userId, int $version): void;

    public function forget(int $userId): void;

    /** 全员失效用代际键或等价机制实现，禁止 SCAN/FLUSHDB 影响其他业务键。 */
    public function forgetAll(): void;
}
