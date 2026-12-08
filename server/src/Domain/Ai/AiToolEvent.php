<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 工具闸门审计事件；只带摘要与脱敏结果，不带原始秘密。 */
final readonly class AiToolEvent
{
    public function __construct(
        public int $orgId,
        public int $actorId,
        public string $requestId,
        public string $tool,
        public AiToolTier $tier,
        public string $state,
        public ?string $errorCode,
        public string $inputDigest,
        public string $outputDigest,
        public int $latencyMs,
    ) {
        if ($orgId < 1 || $actorId < 1 || $latencyMs < 0 || $tool === '') {
            throw new \InvalidArgumentException('AI 工具审计事件非法');
        }
        if (!in_array($state, [AiToolOutcome::SUCCEEDED, AiToolOutcome::REJECTED, AiToolOutcome::FAILED], true)) {
            throw new \InvalidArgumentException('AI 工具审计流转状态非法');
        }
        if (($state === AiToolOutcome::SUCCEEDED) !== ($errorCode === null)) {
            throw new \InvalidArgumentException('AI 工具审计错误码与流转状态不一致');
        }
        if (strpbrk($requestId, "\r\n") !== false
            || preg_match('/^[0-9a-f]{64}$/', $inputDigest) !== 1
            || preg_match('/^[0-9a-f]{64}$/', $outputDigest) !== 1) {
            throw new \InvalidArgumentException('AI 工具审计请求号或摘要非法');
        }
    }
}
