<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\Middleware\SudoMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Tests\Support\Security\FakeSudoStore;
use Sandadmin\Tests\Support\Security\FixedSecurityClock;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class SudoMiddlewareTest extends TestCase
{
    private const NOW = 1700000100;

    private FakeSudoStore $sudoStore;

    private FixedSecurityClock $clock;

    private SudoMiddleware $middleware;

    protected function setUp(): void
    {
        $this->sudoStore = new FakeSudoStore();
        $this->clock = new FixedSecurityClock((new \DateTimeImmutable('@' . self::NOW))->setTimezone(new \DateTimeZone('UTC')));
        $this->middleware = new SudoMiddleware($this->sudoStore, $this->clock, new RequestContextStore());
        $this->sudoStore->addSession(10, 1, $this->clock->now()->add(new \DateInterval('PT2H')));
        $this->sudoStore->grantSudo(1, 10, $this->clock->now()->add(new \DateInterval('PT10M')), $this->clock->now(), 'general');
    }

    protected function tearDown(): void
    {
        Context::destroy();
        parent::tearDown();
    }

    public function testActiveWindowPassesToDownstream(): void
    {
        $request = $this->requestWithUser(new AuthenticatedUser('1', 1, 10));

        $response = $this->middleware->process($request, static fn (Request $current): Response => new Response(204));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testPhasedDisabledModePassesWithoutSession(): void
    {
        $middleware = new SudoMiddleware(enforcementEnabled: false);

        $response = $middleware->process($this->requestWithUser(null), static fn (): Response => new Response(204));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testPhasedDisabledModeStillEnforcesSudoForCookieSession(): void
    {
        $middleware = new SudoMiddleware($this->sudoStore, $this->clock, new RequestContextStore(), enforcementEnabled: false);
        $this->sudoStore->addSession(20, 2, $this->clock->now()->add(new \DateInterval('PT2H')));

        $response = $middleware->process($this->requestWithUser(new AuthenticatedUser('2', 1, 20)), static fn (): Response => new Response(204));
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(403, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('SUDO_REQUIRED', $body['code']);
    }

    public function testUnauthenticatedOrSessionlessUserIsRejectedAsUnauthenticated(): void
    {
        $response = $this->middleware->process($this->requestWithUser(new AuthenticatedUser('1', 1)), static fn (Request $current): Response => new Response(204));
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(401, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('UNAUTHENTICATED', $body['code']);
    }

    public function testMissingWindowReturnsContractSudoRequired(): void
    {
        $this->sudoStore->addSession(20, 2, $this->clock->now()->add(new \DateInterval('PT2H')));
        $downstream = false;
        $response = $this->middleware->process(
            $this->requestWithUser(new AuthenticatedUser('2', 1, 20)),
            static function (Request $current) use (&$downstream): Response {
                $downstream = true;

                return new Response(204);
            },
        );
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(403, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('SUDO_REQUIRED', $body['code']);
        self::assertFalse($downstream);
    }

    public function testExpiredWindowIsRejected(): void
    {
        $this->clock->advanceSeconds(601);
        $response = $this->middleware->process($this->requestWithUser(new AuthenticatedUser('1', 1, 10)), static fn (Request $current): Response => new Response(204));
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(403, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('SUDO_REQUIRED', $body['code']);
    }

    public function testSameMiddlewareInstanceDoesNotLeakWindowAcrossRequests(): void
    {
        $first = $this->requestWithUser(new AuthenticatedUser('1', 1, 10), 'req-one');
        $passed = $this->middleware->process($first, static fn (Request $current): Response => new Response(204));
        self::assertSame(204, $passed->getStatusCode());
        Context::destroy();

        $this->sudoStore->addSession(20, 2, $this->clock->now()->add(new \DateInterval('PT2H')));
        $second = $this->requestWithUser(new AuthenticatedUser('2', 1, 20), 'req-two');
        $rejected = $this->middleware->process($second, static fn (Request $current): Response => new Response(204));
        self::assertSame(403, $rejected->getStatusCode());
    }

    private function requestWithUser(?AuthenticatedUser $user, string $requestId = 'req-test'): Request
    {
        Context::destroy();
        $request = new Request("GET /api/admin/v1/users HTTP/1.1\r\nHost: localhost\r\n\r\n");
        Context::reset(new ArrayObject([Request::class => $request], ArrayObject::ARRAY_AS_PROPS));
        $contexts = new RequestContextStore();
        $contexts->set(new RequestContext($user, $requestId));

        return $request;
    }
}
