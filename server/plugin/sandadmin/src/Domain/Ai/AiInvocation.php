<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 一次统一模型调用。messages 按时间从旧到新排列，outputSchema 只在 structured 操作使用。 */
final readonly class AiInvocation
{
    /**
     * @param list<AiMessage> $messages
     * @param array<string, mixed>|null $outputSchema
     */
    private function __construct(
        public AiOperation $operation,
        public int $orgId,
        public string $scene,
        public array $messages,
        public int $maxOutputTokens,
        public string $requestId,
        public ?array $outputSchema,
        public int $timeoutMs,
    ) {
        if ($orgId < 1) {
            throw new \InvalidArgumentException('组织号必须是正整数');
        }
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $scene)) {
            throw new \InvalidArgumentException('场景名必须是小写蛇形或连字符标识');
        }
        if ($messages === []) {
            throw new \InvalidArgumentException('AI 调用至少要有一条消息');
        }
        if ($maxOutputTokens < 1) {
            throw new \InvalidArgumentException('输出 Token 上限必须是正整数');
        }
        if ($requestId === '' || strpbrk($requestId, "\r\n") !== false) {
            throw new \InvalidArgumentException('request_id 不能为空或含换行');
        }
        if ($timeoutMs < 1 || $timeoutMs > 120000) {
            throw new \InvalidArgumentException('AI 调用超时必须在 1 毫秒到 120 秒之间');
        }
        if ($operation === AiOperation::Structured && $outputSchema === null) {
            throw new \InvalidArgumentException('结构化输出必须提供 JSON Schema');
        }
        if ($operation !== AiOperation::Structured && $outputSchema !== null) {
            throw new \InvalidArgumentException('只有结构化输出可以携带 JSON Schema');
        }
        if ($outputSchema !== null) {
            AiSchemaValidator::assertSchema($outputSchema);
        }
    }

    /** @param list<AiMessage> $messages */
    public static function chat(int $orgId, string $scene, array $messages, int $maxOutputTokens, string $requestId): self
    {
        return new self(AiOperation::Chat, $orgId, $scene, $messages, $maxOutputTokens, $requestId, null, 30000);
    }

    public static function completion(int $orgId, string $scene, string $prompt, int $maxOutputTokens, string $requestId): self
    {
        return new self(
            AiOperation::Completion,
            $orgId,
            $scene,
            [new AiMessage(AiRole::User, $prompt)],
            $maxOutputTokens,
            $requestId,
            null,
            30000,
        );
    }

    /**
     * @param list<AiMessage> $messages
     * @param array<string, mixed> $outputSchema
     */
    public static function structured(int $orgId, string $scene, array $messages, array $outputSchema, int $maxOutputTokens, string $requestId): self
    {
        return new self(AiOperation::Structured, $orgId, $scene, $messages, $maxOutputTokens, $requestId, $outputSchema, 30000);
    }

    /** @param list<AiMessage> $messages */
    public function withMessages(array $messages): self
    {
        return new self($this->operation, $this->orgId, $this->scene, $messages, $this->maxOutputTokens, $this->requestId, $this->outputSchema, $this->timeoutMs);
    }

    public function withTimeout(int $timeoutMs): self
    {
        return new self($this->operation, $this->orgId, $this->scene, $this->messages, $this->maxOutputTokens, $this->requestId, $this->outputSchema, $timeoutMs);
    }

    public function withMaxOutput(int $maxOutputTokens): self
    {
        return new self($this->operation, $this->orgId, $this->scene, $this->messages, $maxOutputTokens, $this->requestId, $this->outputSchema, $this->timeoutMs);
    }
}
