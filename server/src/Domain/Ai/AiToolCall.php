<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 模型请求调用工具的意图；它只是意图，必须再经 AiToolSandbox 闸后才可执行。 */
final readonly class AiToolCall
{
    /** @param array<string, mixed> $arguments */
    public function __construct(
        public string $name,
        public array $arguments,
    ) {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name)) {
            throw new \InvalidArgumentException('工具名只能含字母数字下划线连字符且不超过 64 字符');
        }
    }
}
