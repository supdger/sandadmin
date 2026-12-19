<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;

/** 供应商线协议组装；密钥只在内存拼请求头，永不进入日志或响应。 */
final readonly class AiProviderWire
{
    /**
     * @param list<array{role:string,content:string}> $history
     *
     * @return array{url:string,headers:array<string,string>,body:string}
     */
    public static function request(AiProviderConfig $provider, string $secret, array $history, string $message, AiChatPlan $plan): array
    {
        $headers = [
            'content-type' => 'application/json',
            'accept' => 'text/event-stream',
        ];
        if ($provider->driver === 'anthropic') {
            $headers['x-api-key'] = $secret;
            $headers['anthropic-version'] = '2023-06-01';
            $body = [
                'model' => $plan->model,
                'max_tokens' => $plan->agent->maxOutputTokens,
                'stream' => true,
                'system' => $plan->systemPrompt(),
                'messages' => self::anthropicMessages($history, $message),
            ];
            $tools = self::anthropicTools($plan);
            if ($tools !== []) {
                $body['tools'] = $tools;
            }
        } else {
            $headers['authorization'] = 'Bearer ' . $secret;
            $body = [
                'model' => $plan->model,
                'stream' => true,
                'stream_options' => ['include_usage' => true],
                'messages' => array_merge(
                    [['role' => 'system', 'content' => $plan->systemPrompt()]],
                    self::openAiMessages($history),
                    [['role' => 'user', 'content' => $message]],
                ),
                'max_tokens' => $plan->agent->maxOutputTokens,
            ];
            $tools = self::openAiTools($plan);
            if ($tools !== []) {
                $body['tools'] = $tools;
                $body['tool_choice'] = 'auto';
            }
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('upstream request encoding failed');
        }

        return ['url' => self::url($provider), 'headers' => $headers, 'body' => $json];
    }

    /**
     * @param list<array{role:string,content:string}> $history
     *
     * @return list<array{role:string,content:string}>
     */
    private static function openAiMessages(array $history): array
    {
        $messages = [];
        foreach ($history as $item) {
            if (in_array($item['role'], ['user', 'assistant'], true) && $item['content'] !== '') {
                $messages[] = ['role' => $item['role'], 'content' => $item['content']];
            }
        }

        return $messages;
    }

    /**
     * @param list<array{role:string,content:string}> $history
     *
     * @return list<array{role:string,content:string}>
     */
    private static function anthropicMessages(array $history, string $message): array
    {
        $messages = self::openAiMessages($history);
        $messages[] = ['role' => 'user', 'content' => $message];

        return $messages;
    }

    /** @return list<array<string, mixed>> */
    private static function openAiTools(AiChatPlan $plan): array
    {
        $tools = [];
        foreach ($plan->toolDefinitions() as $tool) {
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => self::wireSchema($tool['parameters']),
                ],
            ];
        }

        return $tools;
    }

    /** @return list<array<string, mixed>> */
    private static function anthropicTools(AiChatPlan $plan): array
    {
        $tools = [];
        foreach ($plan->toolDefinitions() as $tool) {
            $tools[] = [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'input_schema' => self::wireSchema($tool['parameters']),
            ];
        }

        return $tools;
    }

    /**
     * 空 properties 必须编码成 JSON 对象而不是数组，否则供应商会拒绝工具定义。
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function wireSchema(array $schema): array
    {
        if (($schema['properties'] ?? null) === []) {
            $schema['properties'] = new \stdClass();
        }

        return $schema;
    }

    private static function url(AiProviderConfig $provider): string
    {
        $parts = parse_url(rtrim($provider->endpoint, '/'));
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            throw AiModuleException::invalid(['endpoint' => [ErrorText::detail('ai_provider_endpoint_invalid')]]);
        }
        $path = rtrim(is_string($parts['path'] ?? null) ? $parts['path'] : '', '/');
        if (!str_ends_with($path, '/v1')) {
            $path .= '/v1';
        }
        $suffix = $provider->driver === 'anthropic' ? '/messages' : '/chat/completions';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $parts['host'] . $port . $path . $suffix;
    }
}
