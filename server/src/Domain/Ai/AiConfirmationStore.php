<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 高危确认令牌的一次性核销账本；consume 必须在共享存储中原子完成。 */
interface AiConfirmationStore
{
    public function put(string $nonceHash, int $expiresAt): void;

    /** 未过期且首次核销返回 true；过期、 unknown 或已核销返回 false */
    public function consume(string $nonceHash, int $now): bool;
}
