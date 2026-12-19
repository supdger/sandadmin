<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

/** 上游流式事件归一化结果；工具参数在完整收齐后才发出。 */
final readonly class AiStreamChunk
{
    /** @param array<string, mixed> $arguments */
    private function __construct(
        public string $kind,
        public string $text = '',
        public string $tool = '',
        public string $toolCallId = '',
        public array $arguments = [],
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public string $error = '',
    ) {
    }

    public static function text(string $text): self
    {
        return new self('text', text: $text);
    }

    /** @param array<string, mixed> $arguments */
    public static function tool(string $tool, string $toolCallId, array $arguments): self
    {
        return new self('tool', tool: $tool, toolCallId: $toolCallId, arguments: $arguments);
    }

    public static function usage(int $promptTokens, int $completionTokens): self
    {
        return new self('usage', promptTokens: $promptTokens, completionTokens: $completionTokens);
    }

    public static function done(): self
    {
        return new self('done');
    }

    public static function error(string $error): self
    {
        return new self('error', error: $error);
    }
}
