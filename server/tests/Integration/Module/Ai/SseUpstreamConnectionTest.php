<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Http\SseUpstreamConnection;
use Sandadmin\Module\Ai\AiSseParser;
use Sandadmin\Module\Ai\ProviderStreamDecoder;
use Sandadmin\Tests\Support\Ai\LocalHttpServer;

/** 本地真实 socket 回环上游；验证非阻塞连接、SSE 分片与完成收尾，不用假替身。 */
final class SseUpstreamConnectionTest extends TestCase
{
    public function testOpenAiSseBytesArriveAndDecode(): void
    {
        $server = LocalHttpServer::start(dirname(__DIR__, 3) . '/Support/Ai/ai_realtime_test_server.php');
        try {
            $gate = new OutboundAddressGate(
                ['127.0.0.1', 'localhost'],
                static fn (string $host): array => $host === 'localhost' ? ['127.0.0.1'] : [],
            );
            $bytes = '';
            $done = false;
            $failure = '';
            $connection = new SseUpstreamConnection(
                str_replace('127.0.0.1', 'localhost', $server->url) . '/v1/chat/completions',
                'POST',
                ['content-type' => 'application/json', 'accept' => 'text/event-stream'],
                '{}',
                $gate,
                static function (string $chunk) use (&$bytes): void {
                    $bytes .= $chunk;
                },
                static function () use (&$done): void {
                    $done = true;
                },
                static function (string $kind, string $message) use (&$failure): void {
                    $failure = $kind . ':' . $message;
                },
            );
            for ($round = 0; $round < 500 && !$done && $failure === ''; $round++) {
                $connection->tick();
                usleep(5000);
            }
            self::assertSame('', $failure);
            self::assertTrue($done, '上游 EOF 后必须完成收尾');
            self::assertStringContainsString('data:', $bytes);
            $parser = new AiSseParser();
            $decoder = new ProviderStreamDecoder('openai');
            $text = '';
            $usage = null;
            foreach ($parser->feed($bytes) as $frame) {
                foreach ($decoder->feed($frame['event'], $frame['data']) as $chunk) {
                    if ($chunk->kind === 'text') {
                        $text .= $chunk->text;
                    }
                    if ($chunk->kind === 'usage') {
                        $usage = $chunk;
                    }
                }
            }
            self::assertSame('你好，老板', $text);
            self::assertNotNull($usage);
            self::assertSame(11, $usage->promptTokens);
        } finally {
            $server->stop();
        }
    }
    public function testUpstreamTimeoutFailsWithoutHanging(): void
    {
        $server = LocalHttpServer::start(dirname(__DIR__, 3) . '/Support/Ai/ai_realtime_test_server.php');
        try {
            $gate = new OutboundAddressGate(['127.0.0.1']);
            $failure = '';
            $connection = new SseUpstreamConnection(
                $server->url . '/slow/v1/chat/completions',
                'POST',
                ['content-type' => 'application/json', 'accept' => 'text/event-stream'],
                '{}',
                $gate,
                static function (): void {
                },
                static function (): void {
                },
                static function (string $kind, string $message) use (&$failure): void {
                    $failure = $kind . ':' . $message;
                },
                1,
            );
            for ($round = 0; $round < 300 && $failure === ''; $round++) {
                $connection->tick();
                usleep(20000);
            }
            self::assertStringStartsWith('timeout:', $failure, '慢上游必须在超时窗口内收尾');
        } finally {
            $server->stop();
        }
    }
}
