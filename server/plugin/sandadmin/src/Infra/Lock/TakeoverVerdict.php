<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 执行器失联与接管判定结果。
 */
final class TakeoverVerdict
{
    /** @param list<string> $reasons */
    public function __construct(
        public readonly TakeoverDecision $decision,
        public readonly bool $heartbeatWarning,
        public readonly array $reasons,
    ) {
    }

    public function canTakeover(): bool
    {
        return $this->decision === TakeoverDecision::AllowTakeover;
    }

    public function requiresManualRecovery(): bool
    {
        return $this->decision === TakeoverDecision::ManualRecovery;
    }
}
