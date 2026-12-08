<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 统一模型供应商端口：对话、补全、结构化输出共用同一调用形状。
 * 实现必须在传输层执行 invocation.timeoutMs，不做隐藏重试，并按
 * OpenAI 兼容、Anthropic、Gemini 或本地模型的 wire 差异做入出参归一化。
 * 实现必须把传输错误、超时、限流、上游失败与响应契约错误归一化为
 * AiProviderException；不得抛出带密钥或完整上游响应原文的异常。
 * 成功结果必须保持操作类型、供应商身份、币种一致，并带非零 Token 用量；
 * 缺用量或身份不一致一律按响应契约错误处理。
 */
interface AiProviderInterface
{
    public function profile(): AiProviderSpec;

    public function invoke(AiInvocation $invocation): AiResult;
}
