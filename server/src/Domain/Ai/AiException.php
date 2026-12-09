<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** SandAI 运行层业务拒绝；message 不含堆栈、密钥与供应商原文。 */
final class AiException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode,
        ?\Throwable $previous = null,
    ) {
        if ($message === '') {
            throw new \InvalidArgumentException('message 不能为空');
        }
        if (preg_match('/^AI_[A-Z0-9_]+$/', $errorCode) !== 1) {
            throw new \InvalidArgumentException('AI 错误码必须是 AI_ 开头的大写蛇形');
        }
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
