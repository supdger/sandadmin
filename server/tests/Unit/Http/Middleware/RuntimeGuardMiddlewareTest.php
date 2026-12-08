<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\Middleware\RuntimeGuardMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\DatabaseUse;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;
use Sandadmin\Tests\Support\ManualTicker;
use Webman\Http\Request;
use Webman\Http\Response;
use Workerman\Connection\TcpConnection;

final class RuntimeGuardMiddlewareTest extends TestCase
{
    public function testRequestCountStartsAndEndsAroundHandler(): void
    {
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(new RequestContextStore(), new ProcessRecycle(0, 0), $drain);
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");
        $connection = $this->getMockBuilder(TcpConnection::class)->disableOriginalConstructor()->getMock();
        $connection->id = 41;
        $request->connection = $connection;
        $seen = null;

        $response = $middleware->process($request, static function () use ($drain, &$seen): Response {
            $seen = $drain->inFlightRequests();
            return new Response(200, [], 'ok');
        });

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $seen);
        self::assertSame(0, $drain->inFlightRequests());
    }

    public function testProbeStyleRequestDoesNotConnectDatabase(): void
    {
        $database = new ProcessDatabase([
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'unreachable',
            'username' => 'unreachable',
            'password' => '',
            'connect_timeout' => 1,
        ]);
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(new RequestContextStore(), new ProcessRecycle(0, 0), $drain, $database);
        $request = new Request("GET /health/live HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $middleware->process($request, static fn (): Response => new Response(200, [], 'ok'));

        self::assertSame(200, $response->getStatusCode());
    }


    public function testCleansEveryUsedConnectionAfterFailure(): void
    {
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $use = DatabaseUse::begin(null);
        $cleaned = [];
        $use->defer(static function () use (&$cleaned): void {
            $cleaned[] = 'primary';
        });
        $use->defer(static function () use (&$cleaned): void {
            $cleaned[] = 'replica';
        });
        $middleware = new RuntimeGuardMiddleware(
            new RequestContextStore(),
            new ProcessRecycle(0, 0),
            $drain,
            null,
            null,
            static fn (): DatabaseUse => $use,
        );
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        try {
            $middleware->process($request, static function (): Response {
                throw new \RuntimeException('下游失败');
            });
            self::fail('下游异常未透出');
        } catch (\RuntimeException) {
        }

        self::assertSame(['replica', 'primary'], $cleaned);
        self::assertSame(0, $drain->inFlightRequests());
    }

    public function testRequestCountEndsWhenHandlerThrows(): void
    {
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(new RequestContextStore(), new ProcessRecycle(0, 0), $drain);
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        try {
            $middleware->process($request, static function (): Response {
                throw new \RuntimeException('下游失败');
            });
            self::fail('下游异常未透出');
        } catch (\RuntimeException) {
        }

        self::assertSame(0, $drain->inFlightRequests());
    }
}
