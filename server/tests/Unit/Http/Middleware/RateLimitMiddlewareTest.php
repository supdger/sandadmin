<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\RateLimitDecision;
use Sandadmin\Domain\Security\RateLimitStore;
use Sandadmin\Http\Middleware\RateLimitMiddleware;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class RateLimitMiddlewareTest extends TestCase
{
    private FakeLimitStore $fakeStore;

    /** @param array<string, string> $post */
    private function request(string $method, string $path, array $post = []): Request
    {
        $body = http_build_query($post);
        $buffer = strtoupper($method) . ' ' . $path . " HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;

        return new class($buffer) extends Request {
            public function getRemoteIp(): string
            {
                return '203.0.113.9';
            }
        };
    }

    private function store(): RateLimitStore
    {
        $this->fakeStore = new FakeLimitStore();

        return $this->fakeStore;
    }

    /** @param array<string, mixed> $rules */
    private function middleware(array $rules = []): RateLimitMiddleware
    {
        return new RateLimitMiddleware(
            $this->store(),
            $rules + [
                'public' => ['ip_limit' => 20, 'ip_window_seconds' => 1],
                'captcha' => ['ip_limit' => 10, 'verify_ip_limit' => 20, 'ip_window_seconds' => 60],
                'login' => [
                    'ip_limit' => 10,
                    'ip_window_seconds' => 60,
                    'account_limit' => 20,
                    'account_window_seconds' => 3600,
                ],
            ],
            static fn (Request $request): string => $request->getRemoteIp(),
        );
    }

    private function pass(): \Closure
    {
        return static fn (Request $request): Response => new Response(204);
    }

    protected function tearDown(): void
    {
        Context::destroy();
        parent::tearDown();
    }

    public function testUnmatchedPathDoesNotCount(): void
    {
        $response = $this->middleware()->process($this->request('GET', '/api/admin/v1/me'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->fakeStore->hits);
    }

    public function testHealthProbeIsNotCountedBecauseProbeContractForbidsStorageDependency(): void
    {
        $response = $this->middleware()->process($this->request('GET', '/health/live'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->fakeStore->hits);
    }

    public function testLoginCountsGlobalIpLoginIpAndNormalizedAccount(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', '/core/login', ['username' => " Admin\u{200B} "]),
            $this->pass(),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(3, $this->fakeStore->hits);
        self::assertSame('public|ip:203.0.113.9', $this->fakeStore->hits[0]['subject']);
        self::assertSame('login|ip:203.0.113.9', $this->fakeStore->hits[1]['subject']);
        self::assertSame('account', $this->fakeStore->hits[2]['kind']);
        self::assertSame('login|account:admin', $this->fakeStore->hits[2]['subject']);
    }

    public function testRecoveryJsonBodyCountsNormalizedAccount(): void
    {
        $body = json_encode(['account' => " Admin\u{200B} "], JSON_THROW_ON_ERROR);
        $buffer = "POST /api/admin/v1/auth/recovery/email-links HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        $request = new class($buffer) extends Request {
            public function getRemoteIp(): string
            {
                return '203.0.113.9';
            }
        };

        $response = $this->middleware()->process($request, $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(3, $this->fakeStore->hits);
        self::assertSame('recovery|ip:203.0.113.9', $this->fakeStore->hits[1]['subject']);
        self::assertSame('recovery|account:admin', $this->fakeStore->hits[2]['subject']);
    }

    public function testRecoveryIgnoresUsernameWhenChoosingAccountBucket(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', '/api/admin/v1/auth/recovery/email-links', ['username' => 'attacker', 'account' => 'victim']),
            $this->pass(),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('recovery|account:victim', $this->fakeStore->hits[2]['subject']);
    }

    public function testRecoveryWriteUsesIndependentSensitiveRule(): void
    {
        $middleware = $this->middleware([
            'recovery' => [
                'ip_limit' => 7,
                'ip_window_seconds' => 30,
                'account_limit' => 9,
                'account_window_seconds' => 1800,
            ],
        ]);

        $response = $middleware->process($this->request('POST', '/api/admin/v1/auth/recovery/verifications'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(7, $this->fakeStore->hits[1]['limit']);
        self::assertSame(30, $this->fakeStore->hits[1]['window']);
    }

    public function testRecoveryCapabilityReadOnlyUsesPublicBucket(): void
    {
        $response = $this->middleware()->process($this->request('GET', '/api/admin/v1/auth/recovery/capability'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(1, $this->fakeStore->hits);
        self::assertSame('public|ip:203.0.113.9', $this->fakeStore->hits[0]['subject']);
    }

    public function testCaptchaCountsEndpointSeparately(): void
    {
        $response = $this->middleware()->process($this->request('GET', '/core/captcha'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(2, $this->fakeStore->hits);
        self::assertSame('endpoint:GET /core/captcha|ip:203.0.113.9', $this->fakeStore->hits[1]['subject']);
    }

    public function testCaptchaVerifyUsesLooseTwentyPerMinuteDefault(): void
    {
        $response = $this->middleware()->process($this->request('POST', '/api/auth/captcha/verify'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(20, $this->fakeStore->hits[1]['limit']);
        self::assertSame('endpoint:POST /api/auth/captcha/verify|ip:203.0.113.9', $this->fakeStore->hits[1]['subject']);
    }

    public function testLimitedLoginReturns429WithRetryAfterAndStopsDownstream(): void
    {
        $middleware = $this->middleware();
        $this->fakeStore->limited = true;
        $downstream = false;
        $response = $middleware->process(
            $this->request('POST', '/core/login', ['username' => 'admin']),
            static function (Request $request) use (&$downstream): Response {
                $downstream = true;

                return new Response(204);
            },
        );

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('17', $response->getHeader('Retry-After'));
        self::assertFalse($downstream);
        $body = json_decode((string) $response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('RATE_LIMITED', $body['code']);
        self::assertArrayHasKey('request_id', $body);
    }

    public function testBrokenStoreFailsClosedForLogin(): void
    {
        $middleware = $this->middleware();
        $this->fakeStore->broken = true;
        $response = $middleware->process($this->request('POST', '/core/login'), $this->pass());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('5', $response->getHeader('Retry-After'));
    }

    public function testOptionsPreflightDoesNotCount(): void
    {
        $response = $this->middleware()->process($this->request('OPTIONS', '/core/login'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->fakeStore->hits);
    }

    public function testSudoVerificationPathIsThrottled(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', '/api/admin/v1/auth/sudo', ['password' => 'not-counted-as-account']),
            $this->pass(),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(2, $this->fakeStore->hits);
        self::assertSame('second_factor|ip:203.0.113.9', $this->fakeStore->hits[1]['subject']);
    }

    public function testMfaStatusReadIsNotInSecondFactorThrottle(): void
    {
        $response = $this->middleware()->process($this->request('GET', '/api/admin/v1/me/mfa'), $this->pass());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->fakeStore->hits);
    }
}

/** 测试替身：记录共享计数入参，按开关模拟超限或存储故障。 */
final class FakeLimitStore implements RateLimitStore
{
    /** @var list<array{kind: string, subject: string, limit: int, window: int}> */
    public array $hits = [];

    public bool $limited = false;

    public bool $broken = false;

    public function hit(string $kind, string $subject, int $limit, int $windowSeconds): RateLimitDecision
    {
        $this->hits[] = [
            'kind' => $kind,
            'subject' => $subject,
            'limit' => $limit,
            'window' => $windowSeconds,
        ];
        if ($this->broken) {
            throw new \RuntimeException('store down');
        }

        return new RateLimitDecision(!$this->limited, $this->limited ? 17 : 0);
    }
}
