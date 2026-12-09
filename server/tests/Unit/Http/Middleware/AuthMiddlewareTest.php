<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\SingleOrgContextProvider;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Application\Security\SecurityHeadersConfig;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Http\AuthPublicRoutes;
use Sandadmin\Http\Middleware\AuthMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Tests\Support\HttpStack;
use Sandadmin\Http\Middleware\SecurityHeadersMiddleware;
use Sandadmin\Tests\Support\MapAuthenticator;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class AuthMiddlewareTest extends TestCase
{
    public function testPopulatesRequestContextFromTheCurrentRequestOnly(): void
    {
        $user = new AuthenticatedUser('user-7', 4);
        $stack = HttpStack::create(new MapAuthenticator(['good-token' => $user]));
        $request = self::request("Cookie: sandadmin_session=good-token\r\nX-Request-Id: req-12345678\r\n");
        $stored = null;

        $response = $stack->dispatch($request, function (Request $current) use ($stack, &$stored): Response {
            return $stack->auth->process($current, static function (Request $authenticated) use ($stack, &$stored): Response {
            $context = $stack->contexts->get();
            self::assertNotNull($context);
            self::assertSame('user-7', $context->user?->id);
            self::assertSame(4, $context->authzVersion());
            self::assertSame('req-12345678', $context->requestId);
            $stored = $context;

                return new Response(204);
            });
        });

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('4', $response->getHeader('X-Authz-Version'));
        self::assertInstanceOf(\Sandadmin\Domain\Auth\RequestContext::class, $stored);
        self::assertSame('req-12345678', $stored->requestId);
        // dispatch 收尾已 destroy 上下文：取放口此时应读不到任何请求态
        self::assertNull($stack->contexts->get());
    }

    public function testIgnoresAuthorizationHeaderAndReadsOnlySessionCookie(): void
    {
        $stack = HttpStack::create(new MapAuthenticator(['good-token' => new AuthenticatedUser('user-7', 1)]));
        $request = self::request("Authorization: Bearer good-token\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (Request $request): Response => new Response(204)));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('UNAUTHENTICATED', self::errorCode($response));
    }

    public function testPhasedDisabledModeDoesNotBlockLegacyBearerFrontend(): void
    {
        $middleware = new AuthMiddleware(new MapAuthenticator([]), new RequestContextStore(), enforcementEnabled: false, orgProvider: new SingleOrgContextProvider());
        $request = self::request("Authorization: Bearer legacy-token\r\n");

        try {
            $response = $middleware->process($request, static fn (): Response => new Response(204));
        } finally {
            Context::destroy();
        }

        self::assertSame(204, $response->getStatusCode());
    }

    public function testPhasedDisabledModeStillReadsValidSessionCookie(): void
    {
        $user = new AuthenticatedUser('user-8', 3);
        $middleware = new AuthMiddleware(new MapAuthenticator(['good-token' => $user]), new RequestContextStore(), enforcementEnabled: false, orgProvider: new SingleOrgContextProvider());
        $request = self::request("Cookie: sandadmin_session=good-token\r\n");

        try {
            $response = $middleware->process($request, static function () use ($user): Response {
                $context = (new RequestContextStore())->get();
                self::assertNotNull($context);
                self::assertSame($user->id, $context->user?->id);
                self::assertSame(3, $context->authzVersion());

                return new Response(204);
            });
        } finally {
            Context::destroy();
        }

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('3', $response->getHeader('X-Authz-Version'));
    }

    public function testPhasedDisabledModeKeepsSessionStorageFailureClosed(): void
    {
        $failing = new class implements \Sandadmin\Domain\Auth\Authenticator {
            public function authenticate(string $token): AuthenticatedUser
            {
                throw new \RuntimeException('database down');
            }
        };
        $middleware = new AuthMiddleware($failing, new RequestContextStore(), enforcementEnabled: false, orgProvider: new SingleOrgContextProvider());
        $request = self::request('Cookie: sandadmin_session=' . str_repeat('a', 64) . "\r\n");

        try {
            $response = $middleware->process($request, static fn (): Response => new Response(204));
        } finally {
            Context::destroy();
        }

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('AUTH_UNAVAILABLE', self::errorCode($response));
        self::assertSame('5', $response->getHeader('Retry-After'));
    }

    public function testMissingAndInvalidCredentialsThrowBeforeTheHandler(): void
    {
        $stack = HttpStack::create(new MapAuthenticator([]));
        $called = false;
        $handler = static function (Request $request) use (&$called): Response {
            $called = true;

            return new Response(204);
        };

        $cases = [
            '',
            'Cookie: other=1\r\n',
            'Cookie: sandadmin_session=\r\n',
            'Cookie: sandadmin_session=%20%20\r\n',
        ];
        foreach ($cases as $headers) {
            $response = $stack->dispatch(self::request($headers), fn (Request $current): Response => $stack->auth->process($current, $handler));
            self::assertSame(401, $response->getStatusCode());
            self::assertSame('UNAUTHENTICATED', self::errorCode($response));
        }
        self::assertFalse($called);
    }

    public function testPublicRouteMetadataDoesNotRequireCredential(): void
    {
        $stack = HttpStack::create(new MapAuthenticator([]));
        $request = new Request("GET /api/admin/v1/system/update/probe HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testUnregisteredV1PathFailsClosedAsProtected(): void
    {
        $stack = HttpStack::create(new MapAuthenticator([]));
        $request = new Request("GET /api/admin/v1/not-in-contract HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('UNAUTHENTICATED', self::errorCode($response));
    }

    public function testAuthenticatorStorageFailureIsRejectedInsideTheMiddlewareChain(): void
    {
        $failing = new class implements \Sandadmin\Domain\Auth\Authenticator {
            public function authenticate(string $token): \Sandadmin\Domain\Auth\AuthenticatedUser
            {
                throw new \RuntimeException('database down');
            }
        };
        $stack = HttpStack::create($failing);
        $request = self::request("Cookie: sandadmin_session=valid-token\r\n");

        $response = $stack->auth->process($request, static fn (): Response => new Response(204));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('AUTH_UNAVAILABLE', self::errorCode($response));
        self::assertSame('5', $response->getHeader('Retry-After'));
    }

    public function testRegisteredNonContractRouteDoesNotRequireCredential(): void
    {
        $publicRoutes = new AuthPublicRoutes();
        $publicRoutes->allow('POST', '/api/admin/v1/dev-only-public');
        $stack = HttpStack::create(new MapAuthenticator([]), $publicRoutes);
        $request = new Request("POST /api/admin/v1/dev-only-public HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testRegisteredPublicRouteStillRequiresMatchingMethod(): void
    {
        $publicRoutes = new AuthPublicRoutes();
        $publicRoutes->allow('POST', '/api/admin/v1/dev-only-public');
        $stack = HttpStack::create(new MapAuthenticator([]), $publicRoutes);
        $request = new Request("GET /api/admin/v1/dev-only-public HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testDevelopmentStreamPathCanBeExplicitlyPublic(): void
    {
        $publicRoutes = new AuthPublicRoutes();
        $publicRoutes->allow('GET', '/api/dev/stream/ping');
        $stack = HttpStack::create(new MapAuthenticator([]), $publicRoutes);
        $request = new Request("GET /api/dev/stream/ping HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testUnregisteredDevelopmentPathRequiresCredential(): void
    {
        $stack = HttpStack::create(new MapAuthenticator([]));
        $request = new Request("GET /api/dev/bench/auth HTTP/1.1\r\nHost: example.test\r\n\r\n");

        $response = $stack->dispatch($request, fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testAuthenticationRejectionStillPassesThroughSecurityHeaders(): void
    {
        $stack = HttpStack::create(new MapAuthenticator([]));
        $request = self::request('');
        $headers = new SecurityHeadersMiddleware(SecurityHeadersConfig::fromArray([]));

        $response = $headers->process(
            $request,
            fn (Request $current): Response => $stack->auth->process($current, static fn (): Response => new Response(204)),
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame('DENY', $response->getHeader('X-Frame-Options'));
        self::assertSame("default-src 'none'", $response->getHeader('Content-Security-Policy-Report-Only'));
    }

    public function testSessionCookieNameMatchesTheContract(): void
    {
        self::assertSame('sandadmin_session', SessionCookie::NAME);
        self::assertSame('/', SessionCookie::PATH);
        self::assertSame('Lax', SessionCookie::SAME_SITE);
    }

    private static function errorCode(Response $response): string
    {
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertIsString($body['code'] ?? null);

        return $body['code'];
    }

    private static function request(string $headers): Request
    {
        $block = $headers === '' ? '' : rtrim($headers, "\r\n") . "\r\n";

        return new Request("GET /api/admin/v1/me HTTP/1.1\r\nHost: example.test\r\n{$block}\r\n");
    }
}
