<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Http\SseUpstreamConnection;
use Sandadmin\Module\Ai\AiSseParser;
use Sandadmin\Module\Ai\ProviderStreamDecoder;
use Sandadmin\Tests\Support\Ai\BlackholeTcpServer;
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
    public function testPublicPlainHttpIsRejectedAfterResolution(): void
    {
        $gate = new OutboundAddressGate(
            ['provider.internal'],
            static fn (string $host): array => $host === 'provider.internal' ? ['8.8.8.8'] : [],
        );

        try {
            new SseUpstreamConnection(
                'http://provider.internal/v1/chat/completions',
                'POST',
                ['content-type' => 'application/json'],
                '{}',
                $gate,
                static function (): void {
                },
                static function (): void {
                },
                static function (): void {
                },
            );
            self::fail('公网明文 HTTP 未被拦截');
        } catch (OutboundException $error) {
            self::assertSame('ssrf', $error->kind());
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

    public function testTruncatedContentLengthFailsInsteadOfCompleting(): void
    {
        $server = LocalHttpServer::start(dirname(__DIR__, 3) . '/Support/Ai/ai_realtime_test_server.php');
        try {
            $gate = new OutboundAddressGate(['127.0.0.1']);
            $done = false;
            $failure = '';
            $connection = new SseUpstreamConnection(
                $server->url . '/truncated/v1/chat/completions',
                'POST',
                ['content-type' => 'application/json', 'accept' => 'text/event-stream'],
                '{}',
                $gate,
                static function (): void {
                },
                static function () use (&$done): void {
                    $done = true;
                },
                static function (string $kind, string $message) use (&$failure): void {
                    $failure = $kind . ':' . $message;
                },
                3,
            );
            for ($round = 0; $round < 300 && !$done && $failure === ''; $round++) {
                $connection->tick();
                usleep(10000);
            }
            self::assertFalse($done, '截断响应不能按成功完成');
            self::assertSame('transport:closed_early', $failure);
        } finally {
            $server->stop();
        }
    }

    public function testTlsHandshakeDoesNotBlockEventLoop(): void
    {
        $server = BlackholeTcpServer::start();
        try {
            $gate = new OutboundAddressGate(['127.0.0.1']);
            $failure = '';
            $started = microtime(true);
            $connection = new SseUpstreamConnection(
                'https://127.0.0.1:' . $server->port,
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
            $constructorMs = (microtime(true) - $started) * 1000;
            self::assertLessThan(300, $constructorMs, 'TLS 握手必须在 tick 中推进，不能堵在建连入口');
            for ($round = 0; $round < 200 && $failure === ''; $round++) {
                $connection->tick();
                usleep(10000);
            }
            self::assertSame('timeout:timeout', $failure, '不应答的 TLS 上游必须按超时失败');
        } finally {
            $server->stop();
        }
    }
}
