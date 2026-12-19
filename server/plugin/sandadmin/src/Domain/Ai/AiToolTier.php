<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

enum AiToolTier: string
{
    case Read = 'read';
    case Write = 'write';
    case HighRisk = 'high_risk';

    /** 读写分级的序：只读 < 普通写 < 高危写，用于 Agent 与调用通道的分级上限比较。 */
    public function rank(): int
    {
        return match ($this) {
            self::Read => 1,
            self::Write => 2,
            self::HighRisk => 3,
        };
    }

    public function allows(self $tier): bool
    {
        return $tier->rank() <= $this->rank();
    }
}
