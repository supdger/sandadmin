<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * L0/L1 生命周期单飞申请凭证。
 * CLI 与网页申请统一竞争同一单飞槽位，先到者获得执行槽，其余立即拒绝不排队。
 */
final class SingleFlightTicket
{
    public function __construct(
        public readonly string $requestId,
        public readonly string $requestHash,
        public readonly string $source,
        public readonly string $actorRef,
        public readonly bool $idempotentHit = false,
    ) {
        if ($requestId === '' || $requestHash === '') {
            throw new \InvalidArgumentException('requestId 与 requestHash 不能为空');
        }
        if (!in_array($source, ['web', 'cli', 'deployment'], true)) {
            throw new \InvalidArgumentException('不支持的生命周期申请来源：' . $source);
        }
        if ($actorRef === '') {
            throw new \InvalidArgumentException('actorRef 不能为空');
        }
    }
}
