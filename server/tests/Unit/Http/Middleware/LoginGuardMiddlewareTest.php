<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Domain\Security\LoginGuard;
use Sandadmin\Http\Middleware\LoginGuardMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Security\MemoryGuardStore;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class LoginGuardMiddlewareTest extends TestCase
{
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

    protected function tearDown(): void
    {
        Context::destroy();
        parent::tearDown();
    }

    public function testFailedLoginsCoolDownAndNextRequestIsBlocked(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $guard = new LoginGuard(new MemoryGuardStore($clock), new GuardPolicy(3, 4, 10, 40, 100, 60), $clock);
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
        $fail = static fn (Request $request): Response => new Response(401, ['Content-Type' => 'application/json'], '{"code":"UNAUTHENTICATED"}');

        for ($index = 0; $index < 3; $index++) {
            $response = $middleware->process($this->request('POST', '/api/admin/v1/auth/login', ['username' => 'Admin']), $fail);
            self::assertSame(401, $response->getStatusCode());
        }

        $called = false;
        $blocked = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'Admin']),
            static function (Request $request) use (&$called): Response {
                $called = true;

                return new Response(204);
            },
        );
        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('10', $blocked->getHeader('Retry-After'));
        self::assertFalse($called);

        $now += 10;
        $open = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'Admin']),
            static fn (Request $request): Response => loginGuardOkResponse(),
        );
        self::assertSame(200, $open->getStatusCode());
    }

    public function testPasswordChangeFailuresAreThrottled(): void
    {
        $clock = static fn (): int => 1000;
        $guard = new LoginGuard(new MemoryGuardStore($clock), new GuardPolicy(2, 4, 10, 40, 100, 60), $clock);
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
        $fail = static fn (Request $request): Response => new Response(401);

        $middleware->process($this->request('POST', '/api/admin/v1/auth/password/change'), $fail);
        $middleware->process($this->request('POST', '/api/admin/v1/auth/password/change'), $fail);

        $called = false;
        $blocked = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/password/change'),
            static function (Request $request) use (&$called): Response {
                $called = true;

                return new Response(204);
            },
        );
        self::assertSame(429, $blocked->getStatusCode());
        self::assertFalse($called);
    }

    public function testPasswordChangeCountsSessionUserRatherThanSubmittedAccount(): void
    {
        $clock = static fn (): int => 1000;
        $store = new MemoryGuardStore($clock);
        $guard = new LoginGuard($store, new GuardPolicy(3, 4, 10, 40, 100, 60), $clock);
        $middleware = new LoginGuardMiddleware(
            $guard,
            null,
            static fn (Request $request): string => $request->getRemoteIp(),
            static fn (Request $request): string => 'user-7',
        );
        $body = json_encode([
            'code' => 'VALIDATION_FAILED',
            'message' => '当前密码不对，请再输一遍',
            'fields' => ['old_password' => ['当前密码不对，请再输一遍']],
            'request_id' => 'req-password',
        ], JSON_THROW_ON_ERROR);

        $response = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/password/change', ['username' => 'victim']),
            static function (Request $request) use ($body): Response {
                (new RequestContextStore())->set(new RequestContext(new AuthenticatedUser('user-7', 1), 'req-password'));

                return new Response(422, ['Content-Type' => 'application/json'], $body);
            },
        );

        self::assertSame(422, $response->getStatusCode());
        $victim = $store->load('account', hash('sha256', 'login-guard|account|victim'));
        $sessionUser = $store->load('account', hash('sha256', 'login-guard|account|session:user-7'));
        self::assertSame(0, $victim->failures);
        self::assertSame(1, $sessionUser->failures);

        $victimKey = hash('sha256', 'login-guard|account|victim');
        $store->recordFailure('account', $victimKey, new GuardPolicy(3, 4, 10, 40, 100, 60), false, 1000, 2000);
        $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/password/change', ['username' => 'victim']),
            static function (Request $request): Response {
                (new RequestContextStore())->set(new RequestContext(new AuthenticatedUser('user-7', 1), 'req-password'));

                return loginGuardOkResponse();
            },
        );
        self::assertSame(1, $store->load('account', $victimKey)->failures);
    }


    public function testGenericForbiddenAndEmptySuccessDoNotChangeFailures(): void
    {
        $clock = static fn (): int => 1000;
        $store = new MemoryGuardStore($clock);
        $policy = new GuardPolicy(3, 4, 10, 40, 100, 60);
        $guard = new LoginGuard($store, $policy, $clock);
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
        $subject = hash('sha256', 'login-guard|account|login:admin');
        $store->recordFailure('account', $subject, $policy, false, 1000, 2000);

        foreach ([new Response(403), new Response(204), new Response(200, ['Content-Type' => 'application/json'], '{}')] as $downstream) {
            $response = $middleware->process(
                $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'admin']),
                static fn (Request $request): Response => $downstream,
            );
            self::assertSame($downstream->getStatusCode(), $response->getStatusCode());
        }

        self::assertSame(1, $store->load('account', $subject)->failures);
    }

    public function testLoginSuccessWithoutServerVerifiedSessionDoesNotClearSubmittedAccount(): void
    {
        $clock = static fn (): int => 1000;
        $store = new MemoryGuardStore($clock);
        $policy = new GuardPolicy(3, 4, 10, 40, 100, 60);
        $guard = new LoginGuard($store, $policy, $clock);
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
        $subject = hash('sha256', 'login-guard|account|login:admin');
        $store->recordFailure('account', $subject, $policy, false, 1000, 2000);

        $response = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'admin']),
            static fn (Request $request): Response => loginGuardOkResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $store->load('account', $subject)->failures, '请求体账号不能拿来清零');
    }

    public function testCredentialValidationBucketsCountAcrossSensitiveRoutes(): void
    {
        $cases = [
            ['/api/admin/v1/auth/captcha/verify', 'captcha'],
            ['/api/admin/v1/auth/recovery/verifications', 'verification_code'],
            ['/api/admin/v1/auth/recovery/password', 'recovery_code'],
            ['/api/admin/v1/me/mfa/enrollments/confirm', 'mfa_code'],
            ['/api/admin/v1/auth/sudo', 'password'],
        ];
        foreach ($cases as [$path, $field]) {
            $clock = static fn (): int => 1000;
            $store = new MemoryGuardStore($clock);
            $policy = new GuardPolicy(3, 4, 10, 40, 100, 60);
            $guard = new LoginGuard($store, $policy, $clock);
            $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
            $body = json_encode([
                'code' => 'VALIDATION_FAILED',
                'message' => '验证失败',
                'fields' => [$field => ['不正确']],
                'request_id' => 'req-sensitive',
            ], JSON_THROW_ON_ERROR);

            $middleware->process(
                $this->request('POST', $path, ['username' => 'admin']),
                static fn (Request $request): Response => new Response(422, ['Content-Type' => 'application/json'], $body),
            );

            $bucket = str_contains($path, '/recovery/') ? 'recovery:' : (str_contains($path, '/sudo') || str_contains($path, '/mfa/') ? 'session:' : 'login:');
            $subject = hash('sha256', 'login-guard|account|' . $bucket . 'admin');
            if ((str_contains($path, '/sudo') || str_contains($path, '/mfa/')) && $store->load('account', $subject)->failures === 0) {
                // 已登录接口没有会话时只按 IP 计数；账号计数由会话主体用例覆盖。
                $ipSubject = hash('sha256', 'login-guard|ip|203.0.113.9');
                self::assertSame(1, $store->load('ip', $ipSubject)->failures, $path . ' 必须计入凭证错误分桶');
                continue;
            }
            self::assertSame(1, $store->load('account', $subject)->failures, $path . ' 必须计入凭证错误分桶');
        }
    }

    public function testUnmatchedPathDoesNotInspectOrCount(): void
    {
        $guard = new LoginGuard(new MemoryGuardStore(), new GuardPolicy(3, 4, 10, 40, 100, 60));
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
        $response = $middleware->process(
            $this->request('POST', '/api/admin/v1/users'),
            static fn (Request $request): Response => new Response(401),
        );

        self::assertSame(401, $response->getStatusCode());
        $login = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'admin']),
            static fn (Request $request): Response => loginGuardOkResponse(),
        );
        self::assertSame(200, $login->getStatusCode());
    }

    public function testSuccessfulResponseSurvivesGuardClearFailure(): void
    {
        $guard = new LoginGuard(new FailingClearStore(), new GuardPolicy(3, 4, 10, 40, 100, 60));
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());

        $response = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'admin']),
            static fn (Request $request): Response => loginGuardOkResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testBrokenGuardStoreFailsClosed(): void
    {
        $guard = new LoginGuard(new BrokenGuardStore(), new GuardPolicy(3, 4, 10, 40, 100, 60));
        $middleware = new LoginGuardMiddleware($guard, null, static fn (Request $request): string => $request->getRemoteIp());
        $called = false;
        $response = $middleware->process(
            $this->request('POST', '/api/admin/v1/auth/login', ['username' => 'admin']),
            static function (Request $request) use (&$called): Response {
                $called = true;

                return new Response(204);
            },
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('5', $response->getHeader('Retry-After'));
        self::assertFalse($called);
    }
}

function loginGuardOkResponse(): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], '{"code":"OK","message":"操作成功","data":[],"request_id":"req-ok"}');
}

/** 读取正常但成功清理永远失败的防爆破存储替身。 */
final class FailingClearStore implements \Sandadmin\Domain\Security\GuardStore
{
    public function load(string $kind, string $subject): \Sandadmin\Domain\Security\GuardSubject
    {
        return \Sandadmin\Domain\Security\GuardSubject::empty();
    }

    public function recordFailure(
        string $kind,
        string $subject,
        \Sandadmin\Domain\Security\GuardPolicy $policy,
        bool $canLock,
        int $now,
        int $expiresAt,
    ): \Sandadmin\Domain\Security\GuardSubject {
        return \Sandadmin\Domain\Security\GuardSubject::empty();
    }

    public function clear(string $kind, string $subject): void
    {
        throw new \RuntimeException('clear down');
    }

    public function prune(): int
    {
        return 0;
    }
}

/** 永远不可用的防爆破存储替身。 */
final class BrokenGuardStore implements \Sandadmin\Domain\Security\GuardStore
{
    public function load(string $kind, string $subject): \Sandadmin\Domain\Security\GuardSubject
    {
        throw new \RuntimeException('store down');
    }

    public function recordFailure(
        string $kind,
        string $subject,
        \Sandadmin\Domain\Security\GuardPolicy $policy,
        bool $canLock,
        int $now,
        int $expiresAt,
    ): \Sandadmin\Domain\Security\GuardSubject {
        throw new \RuntimeException('store down');
    }

    public function clear(string $kind, string $subject): void
    {
        throw new \RuntimeException('store down');
    }

    public function prune(): int
    {
        return 0;
    }
}
