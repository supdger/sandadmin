<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * L2 生命周期执行租约句柄（资源键固定为 host.plugin.lifecycle，递增 fence_token）。
 */
final readonly class LifecycleLease
{
    public const RESOURCE_KEY = 'host.plugin.lifecycle';
    public const DEFAULT_TTL_MS = 30000;
    public const RENEW_INTERVAL_MS = 5000;

    public function __construct(
        public string $resourceKey,
        public string $ownerId,
        public int $fenceToken,
        public int $ttlMs = self::DEFAULT_TTL_MS,
    ) {
    }
}
