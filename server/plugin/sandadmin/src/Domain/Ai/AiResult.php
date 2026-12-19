<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiResult
{
    /**
     * @param array<string, mixed>|null $structured
     * @param list<AiToolCall> $toolCalls
     */
    public function __construct(
        public AiOperation $operation,
        public string $content,
        public AiUsage $usage,
        public string $provider,
        public string $model,
        public ?array $structured = null,
        public array $toolCalls = [],
        public string $finishReason = 'stop',
    ) {
        if ($operation === AiOperation::Structured && $structured === null) {
            throw new \InvalidArgumentException('结构化结果必须携带结构化数据');
        }
        if ($operation !== AiOperation::Structured && $structured !== null) {
            throw new \InvalidArgumentException('非结构化结果不能携带结构化数据');
        }
        if ($provider === '' || $model === '') {
            throw new \InvalidArgumentException('结果的供应商与模型不能为空');
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new \InvalidArgumentException('结果内容必须是合法 UTF-8');
        }
        if ($finishReason === '' || strpbrk($finishReason, "\r\n") !== false) {
            throw new \InvalidArgumentException('finish_reason 不能为空或含换行');
        }
    }

    public function withUsage(AiUsage $usage): self
    {
        return new self($this->operation, $this->content, $usage, $this->provider, $this->model, $this->structured, $this->toolCalls, $this->finishReason);
    }
}
