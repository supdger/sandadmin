<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** sand_system_id_node 一行永久登记；时间字段在应用内统一为 UTC Unix 毫秒。 */
final readonly class IdNodeRow
{
    public function __construct(
        public int $nodeId,
        public string $deploymentKey,
        public string $allocationMode,
        public ?string $ownerId,
        public ?string $leaseToken,
        public ?int $leaseExpireMs,
        public ?int $heartbeatMs,
        public ?int $reservedUntilMs,
    ) {
    }

    public function occupied(): bool
    {
        return $this->ownerId !== null;
    }

    public function expired(int $dbNowMs): bool
    {
        return $this->ownerId === null || ($this->leaseExpireMs !== null && $this->leaseExpireMs <= $dbNowMs);
    }
}
