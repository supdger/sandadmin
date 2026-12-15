<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\Middleware\RequestContextMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Log\RequestScope;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class RequestContextMiddlewareTest extends TestCase
{
    private RequestScope $scope;

    protected function setUp(): void
    {
        Context::reset();
        $this->scope = new RequestScope();
        $this->scope->clear();
    }

    protected function tearDown(): void
    {
        $this->scope->clear();
        Context::destroy();
    }

    public function testBindsRequestIdBeforeHandler(): void
    {
        $contexts = new RequestContextStore(scope: $this->scope);
        $seen = null;
        $response = (new RequestContextMiddleware($contexts))->process(
            self::request(['X-Request-Id' => 'req-pass1234']),
            function (Request $request) use (&$seen, $contexts): Response {
                $seen = $contexts->get()?->requestId;

                return new Response(200, [], 'ok');
            },
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('req-pass1234', $seen);
        self::assertSame('req-pass1234', $this->scope->fields()['request_id'] ?? null);
        self::assertSame('req-pass1234', self::header($response, 'X-Request-Id'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', self::header($response, 'X-Trace-Id'));
        self::assertSame(self::header($response, 'X-Trace-Id'), $this->scope->fields()['trace_id'] ?? null);
    }

    public function testContinuesInboundTraceparent(): void
    {
        $contexts = new RequestContextStore(scope: $this->scope);
        $traceparent = '00-0123456789abcdef0123456789abcdef-1234567890abcdef-01';
        $response = (new RequestContextMiddleware($contexts))->process(
            self::request(['traceparent' => $traceparent]),
            static fn (Request $request): Response => new Response(200, [], 'ok'),
        );

        self::assertSame('0123456789abcdef0123456789abcdef', self::header($response, 'X-Trace-Id'));
        self::assertSame('0123456789abcdef0123456789abcdef', $this->scope->fields()['trace_id'] ?? null);
    }

    public function testRejectsNonResponseFromHandler(): void
    {
        $this->expectException(\RuntimeException::class);
        (new RequestContextMiddleware())->process(
            self::request(),
            static fn (Request $request): mixed => 'not-a-response',
        );
    }

    private static function header(Response $response, string $name): string
    {
        $value = $response->getHeader($name);
        if (!is_string($value)) {
            throw new \RuntimeException('响应头缺失：' . $name);
        }

        return $value;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(array $headers = []): Request
    {
        $block = '';
        foreach ($headers as $name => $value) {
            $block .= "{$name}: {$value}\r\n";
        }

        return new Request("GET /api/admin/v1/me HTTP/1.1\r\nHost: example.test\r\n{$block}\r\n");
    }
}
