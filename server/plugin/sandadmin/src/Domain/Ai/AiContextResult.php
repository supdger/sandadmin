<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiContextResult
{
    /** @param list<AiMessage> $messages */
    public function __construct(
        public array $messages,
        public int $inputTokens,
        public int $droppedCount,
        public int $clippedCount,
    ) {
        if ($messages === [] || $inputTokens < 1 || $droppedCount < 0 || $clippedCount < 0) {
            throw new \InvalidArgumentException('上下文裁剪结果非法');
        }
    }
}
