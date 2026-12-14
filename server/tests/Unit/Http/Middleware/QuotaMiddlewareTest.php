<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Security\RateBackend;
use Sandadmin\Domain\Security\RateOutcome;
use Sandadmin\Domain\Security\RateRule;
use Sandadmin\Http\Middleware\QuotaMiddleware;
use Sandadmin\Http\RequestContextStore;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class QuotaMiddlewareTest extends TestCase
{
    private FakeRateBackend $backend;

    /**
     * @param array<string, string> $post
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, array $post = [], array $headers = []): Request
    {
        $body = http_build_query($post);
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }
        $buffer = strtoupper($method) . ' ' . $path . " HTTP/1.1\r\nHost: localhost\r\n" . $lines
            . "Content-Type: application/x-www-form-urlencoded\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;

        return new class($buffer) extends Request {
            public function getRemoteIp(): string
            {
                return '203.0.113.9';
            }
        };
    }

    /** @param array<string, mixed> $extra */
    private function middleware(array $extra = []): QuotaMiddleware
    {
        $this->backend = new FakeRateBackend();

        return new QuotaMiddleware(
            $this->backend,
            $extra + [
                'driver' => 'memory',
                'failure_policy' => 'open',
                'rules' => [
                    ['name' => 'ip', 'dimension' => 'ip', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
                    ['name' => 'account', 'dimension' => 'account', 'algorithm' => 'token_bucket', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
                    ['name' => 'key', 'dimension' => 'api_key', 'algorithm' => 'token_bucket', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
                    ['name' => 'route', 'dimension' => 'route', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
                    ['name' => 'org', 'dimension' => 'organization', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
                ],
            ],
            static fn (Request $request): string => $request->getRemoteIp(),
        );
    }

    protected function tearDown(): void
    {
        Context::destroy();
        parent::tearDown();
    }

    public function testFiveDimensionsUseIndependentBucketsAndHeaders(): void
    {
        (new RequestContextStore())->set(new RequestContext(
            new AuthenticatedUser('user-7', 1),
            'req-quota',
            orgId: 7,
            credentialId: hash('sha256', 'verified-session'),
        ));
        $response = $this->middleware()->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => " Admin\u{200B} "], ['Authorization' => 'Bearer secret-token']),
            static fn (Request $request): Response => new Response(204),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('2', $response->getHeader('RateLimit-Limit'));
        self::assertSame('1', $response->getHeader('RateLimit-Remaining'));
        self::assertNotNull($response->getHeader('RateLimit-Reset'));
        self::assertCount(5, $this->backend->hits);
        self::assertSame(['ip', 'account', 'api_key', 'route', 'organization'], array_column($this->backend->hits, 'dimension'));
        foreach ($this->backend->hits as $hit) {
            self::assertStringNotContainsString('secret-token', $hit['key']);
            self::assertStringNotContainsString('admin', $hit['key']);
        }
    }


    public function testSpoofedBodyAccountAndBearerDoNotCreateBuckets(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'victim'], ['Authorization' => 'Bearer forged-token']),
            static fn (Request $request): Response => new Response(204),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['ip', 'route'], array_column($this->backend->hits, 'dimension'));
    }

    public function testLimitedRequestReturnsStandardHeadersAndStopsDownstream(): void
    {
        $middleware = $this->middleware();
        $this->backend->limited = true;
        $called = false;
        $response = $middleware->process(
            $this->request('GET', '/api/admin/v1/users'),
            static function (Request $request) use (&$called): Response {
                $called = true;

                return new Response(204);
            },
        );

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('17', $response->getHeader('Retry-After'));
        self::assertSame('2', $response->getHeader('X-RateLimit-Limit'));
        self::assertSame('0', $response->getHeader('X-RateLimit-Remaining'));
        self::assertFalse($called);
    }

    public function testBrokenBackendCanOpenForOrdinaryRoute(): void
    {
        $middleware = $this->middleware();
        $this->backend->broken = true;
        $response = $middleware->process(
            $this->request('GET', '/api/admin/v1/users'),
            static fn (Request $request): Response => new Response(204),
        );

        self::assertSame(204, $response->getStatusCode());
    }

    public function testBrokenBackendClosesForSensitiveRoute(): void
    {
        $middleware = $this->middleware();
        $this->backend->broken = true;
        $response = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'admin']),
            static fn (Request $request): Response => new Response(204),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('5', $response->getHeader('Retry-After'));
    }

    public function testBrokenBackendDoesNotTreatLoginLogsAsLoginRoute(): void
    {
        $middleware = $this->middleware();
        $this->backend->broken = true;
        $response = $middleware->process(
            $this->request('GET', '/api/admin/v1/login-logs'),
            static fn (Request $request): Response => new Response(204),
        );

        self::assertSame(204, $response->getStatusCode());
    }

    public function testRouteDimensionSeparatesConcreteEndpoints(): void
    {
        $middleware = $this->middleware([
            'rules' => [
                ['name' => 'route', 'dimension' => 'route', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
            ],
        ]);
        $middleware->process($this->request('GET', '/api/admin/v1/users'), static fn (Request $request): Response => new Response(204));
        $middleware->process($this->request('GET', '/api/admin/v1/files'), static fn (Request $request): Response => new Response(204));

        self::assertCount(2, $this->backend->hits);
        self::assertNotSame($this->backend->hits[0]['key'], $this->backend->hits[1]['key']);

        $middleware = $this->middleware([
            'rules' => [
                ['name' => 'route', 'dimension' => 'route', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
            ],
        ]);
        $middleware->process($this->request('GET', '/api/admin/v1/users/1'), static fn (Request $request): Response => new Response(204));
        $middleware->process($this->request('GET', '/api/admin/v1/users/2'), static fn (Request $request): Response => new Response(204));
        self::assertCount(2, $this->backend->hits);
        self::assertSame($this->backend->hits[0]['key'], $this->backend->hits[1]['key']);
    }

    public function testDeclaredRouteTemplateSharesTextParameters(): void
    {
        $middleware = $this->middleware([
            'rules' => [
                ['name' => 'route', 'dimension' => 'route', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
            ],
        ]);
        $first = $this->request('PUT', '/api/admin/v1/menus/system');
        $second = $this->request('PUT', '/api/admin/v1/menus/user');
        $route = new \Webman\Route\Route(['PUT'], '/api/admin/v1/menus/{menu}', static fn (): null => null);
        $first->route = $route;
        $second->route = $route;

        $middleware->process($first, static fn (Request $request): Response => new Response(204));
        $middleware->process($second, static fn (Request $request): Response => new Response(204));

        self::assertCount(2, $this->backend->hits);
        self::assertSame($this->backend->hits[0]['key'], $this->backend->hits[1]['key']);
    }

    public function testInvalidDriverDoesNotFailOpen(): void
    {
        $middleware = new QuotaMiddleware(null, [
            'driver' => 'bad-driver',
            'failure_policy' => 'open',
            'rules' => [
                ['name' => 'ip', 'dimension' => 'ip', 'algorithm' => 'sliding_window', 'limit' => 2, 'window_seconds' => 60, 'paths' => ['/api/admin/v1/*'], 'failure_policy' => 'open'],
            ],
        ], static fn (Request $request): string => $request->getRemoteIp());
        $called = false;

        $response = $middleware->process(
            $this->request('GET', '/api/admin/v1/users'),
            static function (Request $request) use (&$called): Response {
                $called = true;

                return new Response(204);
            },
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertFalse($called);
    }

    public function testUnmatchedPathBypassesBackend(): void
    {
        $response = $this->middleware()->process(
            $this->request('GET', '/health/live'),
            static fn (Request $request): Response => new Response(204),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->backend->hits);
    }
}

/** 测试替身：记录维度与存储键，按开关模拟超限或存储故障。 */
final class FakeRateBackend implements RateBackend
{
    /** @var list<array{key: string, dimension: string}> */
    public array $hits = [];

    public bool $limited = false;

    public bool $broken = false;

    public function consume(string $key, RateRule $rule, int $cost = 1): RateOutcome
    {
        $this->hits[] = ['key' => $key, 'dimension' => $rule->dimension->value];
        if ($this->broken) {
            throw new \RuntimeException('store down');
        }

        return new RateOutcome(!$this->limited, $rule, $this->limited ? 0 : 1, $this->limited ? 17 : 0, time() + 60);
    }

    public function prune(): int
    {
        return 0;
    }
}
