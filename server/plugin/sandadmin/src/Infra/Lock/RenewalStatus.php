<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 租约续租与心跳状态快照。
 */
final class RenewalStatus
{
    public function __construct(
        public readonly DatabaseLease $lease,
        public readonly float $lastRenewedAt,
        public readonly float $lastHeartbeatAt,
        public readonly int $renewCount,
        public readonly int $failureCount,
        public readonly bool $lost,
        public readonly ?string $lostReason,
        public readonly bool $heartbeatWarning,
    ) {
    }
}
