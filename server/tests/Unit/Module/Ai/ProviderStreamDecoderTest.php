<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Ai\AiStreamChunk;
use Sandadmin\Module\Ai\ProviderStreamDecoder;

final class ProviderStreamDecoderTest extends TestCase
{
    public function testOpenAiTextUsageAndToolFragments(): void
    {
        $decoder = new ProviderStreamDecoder('openai');
        $chunks = [];
        $push = static function (array $payload) use ($decoder, &$chunks): void {
            foreach ($decoder->feed('message', json_encode($payload, JSON_THROW_ON_ERROR)) as $chunk) {
                $chunks[] = $chunk;
            }
        };
        $push(['choices' => [['delta' => ['content' => '你'], 'finish_reason' => null]]]);
        $push(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'system_health', 'arguments' => '']]]], 'finish_reason' => null]]]);
        $push(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => '{}']]]], 'finish_reason' => null]]]);
        $push(['choices' => [['delta' => new \stdClass(), 'finish_reason' => 'tool_calls']]]);
        $push(['choices' => [], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2]]);

        self::assertSame('text', $chunks[0]->kind);
        self::assertSame('你', $chunks[0]->text);
        $tool = null;
        $usage = null;
        foreach ($chunks as $chunk) {
            if ($chunk->kind === 'tool') {
                $tool = $chunk;
            }
            if ($chunk->kind === 'usage') {
                $usage = $chunk;
            }
        }
        self::assertInstanceOf(AiStreamChunk::class, $tool);
        self::assertSame('system_health', $tool->tool);
        self::assertSame([], $tool->arguments);
        self::assertInstanceOf(AiStreamChunk::class, $usage);
        self::assertSame(3, $usage->promptTokens);
        $done = $decoder->feed('message', '[DONE]');
        self::assertCount(1, $done);
        self::assertSame('done', $done[0]->kind);
    }

    public function testAnthropicToolAndUsageEvents(): void
    {
        $decoder = new ProviderStreamDecoder('anthropic');
        $chunks = [];
        $feed = static function (string $event, array $payload) use ($decoder, &$chunks): void {
            foreach ($decoder->feed($event, json_encode($payload, JSON_THROW_ON_ERROR)) as $chunk) {
                $chunks[] = $chunk;
            }
        };
        $feed('message_start', ['message' => ['usage' => ['input_tokens' => 9]]]);
        $feed('content_block_start', ['index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'task_queue_status']]);
        $feed('content_block_delta', ['index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']]);
        $feed('content_block_stop', ['index' => 0]);
        $feed('message_delta', ['usage' => ['output_tokens' => 4]]);
        $feed('message_stop', []);

        self::assertSame('tool', $chunks[0]->kind);
        self::assertSame('task_queue_status', $chunks[0]->tool);
        self::assertSame('usage', $chunks[1]->kind);
        self::assertSame(9, $chunks[1]->promptTokens);
        self::assertSame(4, $chunks[1]->completionTokens);
        self::assertSame('done', $chunks[2]->kind);
    }
}
