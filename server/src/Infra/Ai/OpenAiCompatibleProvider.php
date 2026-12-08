<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Sandadmin\Domain\Ai\AiCredentials;
use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiOperation;
use Sandadmin\Domain\Ai\AiProviderException;
use Sandadmin\Domain\Ai\AiProviderInterface;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiResult;
use Sandadmin\Domain\Ai\AiUsage;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;

/** OpenAI 兼容 wire 适配器；传输层执行单次调用超时，不做隐藏重试。 */
final readonly class OpenAiCompatibleProvider implements AiProviderInterface
{
    public function __construct(
        private AiProviderSpec $spec,
        private OutboundHttpClientInterface $client,
        private ?AiCredentials $credentials = null,
    ) {
    }

    public function profile(): AiProviderSpec
    {
        return $this->spec;
    }

    public function invoke(AiInvocation $invocation): AiResult
    {
        if (!$this->spec->supports($invocation->operation)) {
            throw new AiProviderException('供应商不支持该 AI 操作', AiProviderException::UNSUPPORTED);
        }
        $payload = $this->payload($invocation);
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) {
            throw new AiProviderException('AI 请求体编码失败', AiProviderException::CONTRACT);
        }
        $headers = ['content-type' => 'application/json'];
        if ($this->spec->credentialRef !== null) {
            if ($this->credentials === null) {
                throw new AiProviderException('供应商密钥读取器未配置', AiProviderException::CONTRACT);
            }
            $headers['authorization'] = 'Bearer ' . $this->credentials->secret($this->spec->credentialRef);
        }

        try {
            $response = $this->client->request(new OutboundRequest(
                'POST',
                $this->endpoint($invocation->operation),
                $headers,
                $body,
                1,
                false,
                $invocation->timeoutMs,
            ));
        } catch (OutboundException $error) {
            $kind = $error->kind() === 'timeout' ? AiProviderException::TIMEOUT : AiProviderException::TRANSPORT;
            throw new AiProviderException('供应商传输调用失败', $kind, $error);
        }
        if ($response->status === 429) {
            throw new AiProviderException('供应商限流', AiProviderException::RATE_LIMITED);
        }
        if ($response->status < 200 || $response->status >= 300) {
            throw new AiProviderException('供应商返回非成功状态 ' . $response->status, AiProviderException::PROVIDER);
        }

        return $this->result($invocation, $response->body);
    }

    /** @return array<string, mixed> */
    private function payload(AiInvocation $invocation): array
    {
        if ($invocation->operation === AiOperation::Completion) {
            $lastIndex = array_key_last($invocation->messages);
            if (!is_int($lastIndex)) {
                throw new AiProviderException('AI 调用消息为空', AiProviderException::CONTRACT);
            }
            return [
                'model' => $this->spec->model,
                'prompt' => $invocation->messages[$lastIndex]->content,
                'max_tokens' => $invocation->maxOutputTokens,
            ];
        }
        $messages = [];
        foreach ($invocation->messages as $message) {
            $messages[] = ['role' => $message->role->value, 'content' => $message->content];
        }
        $payload = [
            'model' => $this->spec->model,
            'messages' => $messages,
            'max_tokens' => $invocation->maxOutputTokens,
        ];
        if ($invocation->operation === AiOperation::Structured && $invocation->outputSchema !== null) {
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'sandadmin_structured_output',
                    'strict' => true,
                    'schema' => $invocation->outputSchema,
                ],
            ];
        }

        return $payload;
    }

    private function endpoint(AiOperation $operation): string
    {
        $base = rtrim($this->spec->endpoint, '/');

        return $base . ($operation === AiOperation::Completion ? '/v1/completions' : '/v1/chat/completions');
    }

    private function result(AiInvocation $invocation, string $body): AiResult
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new AiProviderException('供应商响应不是合法 JSON', AiProviderException::CONTRACT);
        }
        $choices = $decoded['choices'] ?? null;
        if (!is_array($choices)) {
            throw new AiProviderException('供应商响应缺少 choices', AiProviderException::CONTRACT);
        }
        $choice = $choices[0] ?? null;
        if (!is_array($choice)) {
            throw new AiProviderException('供应商响应缺少 choices', AiProviderException::CONTRACT);
        }
        $content = null;
        if ($invocation->operation === AiOperation::Completion) {
            $text = $choice['text'] ?? null;
            $content = is_string($text) ? $text : null;
        } else {
            $message = $choice['message'] ?? null;
            $text = is_array($message) ? ($message['content'] ?? null) : null;
            $content = is_string($text) ? $text : null;
        }
        if ($content === null) {
            throw new AiProviderException('供应商响应缺少内容', AiProviderException::CONTRACT);
        }
        $usage = $decoded['usage'] ?? null;
        if (!is_array($usage) || !is_numeric($usage['prompt_tokens'] ?? null) || !is_numeric($usage['completion_tokens'] ?? null)) {
            throw new AiProviderException('供应商响应缺少 Token 用量', AiProviderException::CONTRACT);
        }
        $structured = null;
        if ($invocation->operation === AiOperation::Structured) {
            $parsed = json_decode($content, true);
            if (!is_array($parsed)) {
                throw new AiProviderException('结构化供应商响应内容不是 JSON 对象', AiProviderException::CONTRACT);
            }
            $structured = [];
            foreach ($parsed as $key => $value) {
                if (!is_string($key)) {
                    throw new AiProviderException('结构化供应商响应内容必须是 JSON 对象', AiProviderException::CONTRACT);
                }
                $structured[$key] = $value;
            }
        }

        return new AiResult(
            $invocation->operation,
            $content,
            new AiUsage((int) $usage['prompt_tokens'], (int) $usage['completion_tokens'], 0, $this->spec->currency),
            $this->spec->name,
            $this->spec->model,
            $structured,
        );
    }
}
