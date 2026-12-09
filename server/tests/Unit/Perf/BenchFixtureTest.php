<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Perf;

use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Perf\BenchAuthenticator;
use Sandadmin\Tests\Perf\BenchAuthMiddleware;
use Sandadmin\Tests\Perf\BenchController;
use Sandadmin\Tests\Support\HttpStack;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class BenchFixtureTest extends TestCase
{
    protected function setUp(): void
    {
        Context::reset();
    }

    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testEmptyAndJsonEndpointsAreDeterministic(): void
    {
        $controller = new BenchController();
        $empty = $controller->empty(self::request('GET', '/api/dev/bench/empty'));
        self::assertSame(200, $empty->getStatusCode());
        self::assertSame('ok', (string) $empty->rawBody());

        $json = $controller->json(self::request('GET', '/api/dev/bench/json'));
        self::assertSame(200, $json->getStatusCode());
        $decoded = json_decode((string) $json->rawBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['data'] ?? null);
        self::assertSame('OK', $decoded['code']);
        self::assertSame('沙盒压测', $decoded['data']['name']);
        self::assertSame('bench-request', $decoded['request_id']);
    }

    public function testValidationPassAndFailureShapes(): void
    {
        $controller = new BenchController();
        $valid = json_encode([
            'name' => '压测组织',
            'user_id' => 42,
            'ids' => [1, 2],
            'status' => 'enabled',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $validResponse = $controller->validate(self::request('POST', '/api/dev/bench/validate', $valid));
        self::assertSame(200, $validResponse->getStatusCode());
        self::assertStringContainsString('"code":"OK"', (string) $validResponse->rawBody());

        $invalidResponse = $controller->validate(self::request('POST', '/api/dev/bench/validate', '{"name":"x","user_id":"bad","ids":[1]}'));
        self::assertSame(422, $invalidResponse->getStatusCode());
        $decoded = json_decode((string) $invalidResponse->rawBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['fields'] ?? null);
        self::assertSame('VALIDATION_FAILED', $decoded['code']);
        self::assertArrayHasKey('user_id', $decoded['fields']);
    }

    public function testWriteAndCacheEndpointsHaveRealStateAndHitShape(): void
    {
        $controller = new BenchController();
        $write = $controller->writeState(self::request('POST', '/api/dev/bench/write', '{}'));
        self::assertSame(200, $write->getStatusCode());
        $writeRow = json_decode((string) $write->rawBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($writeRow);
        $writeState = $writeRow['data'] ?? null;
        self::assertIsArray($writeState);
        self::assertGreaterThan(0, $writeState['count'] ?? 0);

        $cache = $controller->cacheRead(self::request('GET', '/api/dev/bench/cache-read'));
        self::assertSame(200, $cache->getStatusCode());
        $cacheRow = json_decode((string) $cache->rawBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($cacheRow);
        $cacheEntry = $cacheRow['data'] ?? null;
        self::assertIsArray($cacheEntry);
        self::assertSame('cached', $cacheEntry['value'] ?? null);
        self::assertTrue($cacheEntry['hit'] ?? false);
    }

    public function testAuthMiddlewareUsesRealCookiePathAndRejectsMissingCredential(): void
    {
        $stack = HttpStack::create(new \Sandadmin\Tests\Support\MapAuthenticator([]));
        $middleware = new BenchAuthMiddleware();
        $headers = "Cookie: sandadmin_session=" . BenchAuthenticator::TOKEN . "\r\nX-Request-Id: bench-req-1\r\n";
        $response = $stack->dispatch(
            self::request('GET', '/api/dev/bench/auth', null, $headers),
            static fn (Request $request): Response => $middleware->process($request, static fn (Request $inner): Response => new Response(200, [], 'ok')),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1', $response->getHeader('X-Authz-Version'));

        $rejected = $stack->dispatch(
            self::request('GET', '/api/dev/bench/auth'),
            static fn (Request $request): Response => $middleware->process($request, static fn (Request $inner): Response => new Response(200, [], 'ok')),
        );
        self::assertSame(401, $rejected->getStatusCode());
    }

    private static function request(string $method, string $path, ?string $body = null, string $extraHeaders = ''): \support\Request
    {
        $headers = "Host: example.test\r\n" . $extraHeaders;
        if ($body !== null) {
            $headers .= "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n";
        }
        return new \support\Request($method . ' ' . $path . " HTTP/1.1\r\n" . $headers . "\r\n" . ($body ?? ''));
    }
}
