<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;

/** OpenAI 兼容与 Anthropic SSE 增量帧解码器；只在 JSON 完整帧到达后产出归一化事件。 */
final class ProviderStreamDecoder
{
    /** @var array<int, array{id:string,name:string,arguments:string}> */
    private array $openAiCalls = [];
    /** @var array<int, array{id:string,name:string,arguments:string}> */
    private array $anthropicCalls = [];
    private int $anthropicInputTokens = 0;
    private int $anthropicOutputTokens = 0;

    public function __construct(private readonly string $driver)
    {
    }

    /** @return list<AiStreamChunk> */
    public function feed(string $event, string $data): array
    {
        if ($this->driver === 'anthropic') {
            return $this->anthropic($event, $data);
        }

        return $this->openAi($data);
    }

    /** @return list<AiStreamChunk> */
    private function openAi(string $data): array
    {
        if (trim($data) === '[DONE]') {
            return [AiStreamChunk::done()];
        }
        $decoded = json_decode($data, true);
        if (!is_array($decoded)) {
            return [AiStreamChunk::error(ErrorText::detail('ai_provider_response_invalid'))];
        }
        $json = self::stringKeyed($decoded);
        if (isset($json['error']) && is_array($json['error'])) {
            return [AiStreamChunk::error(ErrorText::detail('ai_provider_error'))];
        }
        $chunks = [];
        $usage = $json['usage'] ?? null;
        if (is_array($usage)) {
            $prompt = is_numeric($usage['prompt_tokens'] ?? null) ? (int) $usage['prompt_tokens'] : 0;
            $completion = is_numeric($usage['completion_tokens'] ?? null) ? (int) $usage['completion_tokens'] : 0;
            if ($prompt > 0 || $completion > 0) {
                $chunks[] = AiStreamChunk::usage($prompt, $completion);
            }
        }
        $choices = $json['choices'] ?? null;
        if (!is_array($choices)) {
            return $chunks;
        }
        foreach ($choices as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $delta = $choice['delta'] ?? null;
            if (is_array($delta)) {
                $text = $delta['content'] ?? null;
                if (is_string($text) && $text !== '') {
                    $chunks[] = AiStreamChunk::text($text);
                }
                $calls = $delta['tool_calls'] ?? null;
                if (is_array($calls)) {
                    foreach ($calls as $call) {
                        if (!is_array($call)) {
                            continue;
                        }
                        $index = is_numeric($call['index'] ?? null) ? (int) $call['index'] : 0;
                        $current = $this->openAiCalls[$index] ?? ['id' => '', 'name' => '', 'arguments' => ''];
                        if (is_string($call['id'] ?? null) && $call['id'] !== '') {
                            $current['id'] = $call['id'];
                        }
                        $function = $call['function'] ?? null;
                        if (is_array($function)) {
                            if (is_string($function['name'] ?? null) && $function['name'] !== '') {
                                $current['name'] = $function['name'];
                            }
                            if (is_string($function['arguments'] ?? null)) {
                                $current['arguments'] .= $function['arguments'];
                            }
                        }
                        $this->openAiCalls[$index] = $current;
                    }
                }
            }
            if (($choice['finish_reason'] ?? null) === 'tool_calls') {
                foreach ($this->openAiCalls as $call) {
                    if ($call['name'] === '') {
                        continue;
                    }
                    $arguments = self::objectArguments($call['arguments']);
                    if ($arguments === null) {
                        $chunks[] = AiStreamChunk::error(ErrorText::detail('ai_provider_response_invalid'));
                        continue;
                    }
                    $chunks[] = AiStreamChunk::tool($call['name'], $call['id'], $arguments);
                }
                $this->openAiCalls = [];
            }
        }

        return $chunks;
    }


    /** @return array<string, mixed>|null */
    private static function objectArguments(string $encoded): ?array
    {
        $trimmed = trim($encoded);
        if ($trimmed === '') {
            return [];
        }
        if (!str_starts_with($trimmed, '{')) {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }

        return self::stringKeyed($decoded);
    }

    /**
     * @param array<array-key, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $decoded): array
    {
        $clean = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /** @return list<AiStreamChunk> */
    private function anthropic(string $event, string $data): array
    {
        $decoded = json_decode($data, true);
        if (!is_array($decoded)) {
            return [];
        }
        $json = self::stringKeyed($decoded);
        if ($event === 'error') {
            return [AiStreamChunk::error(ErrorText::detail('ai_provider_error'))];
        }
        if ($event === 'message_start') {
            $message = $json['message'] ?? null;
            $usage = is_array($message) ? ($message['usage'] ?? null) : null;
            if (is_array($usage) && is_numeric($usage['input_tokens'] ?? null)) {
                $this->anthropicInputTokens = (int) $usage['input_tokens'];
            }
            return [];
        }
        if ($event === 'content_block_start') {
            $index = is_numeric($json['index'] ?? null) ? (int) $json['index'] : 0;
            $block = $json['content_block'] ?? null;
            if (is_array($block) && ($block['type'] ?? null) === 'tool_use') {
                $this->anthropicCalls[$index] = [
                    'id' => is_string($block['id'] ?? null) ? $block['id'] : '',
                    'name' => is_string($block['name'] ?? null) ? $block['name'] : '',
                    'arguments' => '',
                ];
            }
            return [];
        }
        if ($event === 'content_block_delta') {
            $index = is_numeric($json['index'] ?? null) ? (int) $json['index'] : 0;
            $delta = $json['delta'] ?? null;
            if (!is_array($delta)) {
                return [];
            }
            if (($delta['type'] ?? null) === 'text_delta' && is_string($delta['text'] ?? null) && $delta['text'] !== '') {
                return [AiStreamChunk::text($delta['text'])];
            }
            if (($delta['type'] ?? null) === 'input_json_delta' && is_string($delta['partial_json'] ?? null) && isset($this->anthropicCalls[$index])) {
                $this->anthropicCalls[$index]['arguments'] .= $delta['partial_json'];
            }
            return [];
        }
        if ($event === 'content_block_stop') {
            $index = is_numeric($json['index'] ?? null) ? (int) $json['index'] : 0;
            $call = $this->anthropicCalls[$index] ?? null;
            if (!is_array($call) || $call['name'] === '') {
                return [];
            }
            unset($this->anthropicCalls[$index]);
            $arguments = self::objectArguments($call['arguments']);
            if ($arguments === null) {
                return [AiStreamChunk::error(ErrorText::detail('ai_provider_response_invalid'))];
            }

            return [AiStreamChunk::tool($call['name'], $call['id'], $arguments)];
        }
        if ($event === 'message_delta') {
            $usage = $json['usage'] ?? null;
            if (is_array($usage) && is_numeric($usage['output_tokens'] ?? null)) {
                $this->anthropicOutputTokens = (int) $usage['output_tokens'];
            }
            return [];
        }
        if ($event === 'message_stop') {
            $chunks = [];
            if ($this->anthropicInputTokens > 0 || $this->anthropicOutputTokens > 0) {
                $chunks[] = AiStreamChunk::usage($this->anthropicInputTokens, $this->anthropicOutputTokens);
            }
            $chunks[] = AiStreamChunk::done();

            return $chunks;
        }

        return [];
    }
}
