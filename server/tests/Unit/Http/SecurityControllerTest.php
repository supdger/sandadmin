<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Application\Security\SudoService;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SecurityController;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Tests\Support\Security\FakeMfaStore;
use Sandadmin\Tests\Support\Security\FakeSudoStore;
use Sandadmin\Tests\Support\Security\FixedSecurityClock;
use support\Request;
use Webman\Context;

final class SecurityControllerTest extends TestCase
{
    private FakeMfaStore $mfaStore;

    private FakeSudoStore $sudoStore;

    private MfaService $mfa;

    private SecurityController $controller;

    private RequestContextStore $contexts;

    protected function setUp(): void
    {
        $this->mfaStore = new FakeMfaStore();
        $this->sudoStore = new FakeSudoStore();
        $clock = new FixedSecurityClock(new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')));
        $key = base64_encode(str_repeat('k', 32));
        $crypto = new Crypto(EnvKeyProvider::fromSpec('v1=' . $key, ''));
        $this->mfa = new MfaService($this->mfaStore, $crypto, $clock);
        $sudo = new SudoService($this->sudoStore, $this->mfa, $clock);
        $this->contexts = new RequestContextStore();
        $this->controller = new SecurityController($this->mfa, $sudo, $this->contexts);
        $this->mfaStore->addUser(new SecurityUser(1, 'operator', false, false));
        $this->mfaStore->addUser(new SecurityUser(2, 'target', false, false));
    }

    protected function tearDown(): void
    {
        Context::destroy();
        parent::tearDown();
    }

    public function testResetUserMfaRequiresPermission(): void
    {
        $response = $this->controller->resetUserMfa($this->requestAsOperator(), '2');
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(403, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::PERMISSION_DENIED, $body['code']);
    }

    public function testResetUserMfaAllowsHolderAndClearsTargetCredential(): void
    {
        $this->mfaStore->grantPermission(1, PermissionRegistry::USER_RESET_MFA);
        $this->mfaStore->allowReset(1, 2);
        $secret = $this->mfa->startEnrollment(new SecurityUser(2, 'target', false, false))['secret'];
        $this->mfa->confirmEnrollment(2, Totp::codeAt($secret, (new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp()));
        self::assertTrue($this->mfa->hasActiveCredential(2));

        $response = $this->controller->resetUserMfa($this->requestAsOperator(), '2');
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::OK, $body['code']);
        self::assertFalse($this->mfa->hasActiveCredential(2));
        self::assertCount(1, $this->mfaStore->auditEvents);
        self::assertSame('mfa-reset', $this->mfaStore->auditEvents[0]->action);
        self::assertSame(1, $this->mfaStore->auditEvents[0]->actorId);
        self::assertSame(2, $this->mfaStore->auditEvents[0]->targetUserId);
    }


    public function testRebindConfirmRequiresCurrentRebindWindow(): void
    {
        $operator = new SecurityUser(1, 'operator', false, false);
        $secret = $this->mfa->startEnrollment($operator)['secret'];
        $this->mfa->confirmEnrollment(1, Totp::codeAt($secret, (new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp()));
        $replacement = $this->mfa->startRebindEnrollment($operator, 10)['secret'];
        $replacementKey = Totp::base32Decode($replacement);
        self::assertNotNull($replacementKey);
        $time = (new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $code = Totp::codeForCounter($replacementKey, intdiv($time, Totp::PERIOD_SECONDS) + 1);

        $response = $this->controller->confirmMfaEnrollment($this->operatorRequestWithBody('POST /api/admin/v1/me/mfa/enrollments/confirm', ['code' => $code]));
        self::assertSame(422, $response->getStatusCode());

        $this->sudoStore->addSession(10, 1, new \DateTimeImmutable('2026-01-01 01:00:00', new \DateTimeZone('UTC')));
        $now = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
        self::assertTrue($this->sudoStore->grantSudo(1, 10, $now->add(new \DateInterval('PT3M')), $now, 'mfa_rebind'));
        $response = $this->controller->confirmMfaEnrollment($this->operatorRequestWithBody('POST /api/admin/v1/me/mfa/enrollments/confirm', ['code' => $code]));
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::OK, $body['code']);
    }

    public function testSudoPasswordKeepsEdgeWhitespace(): void
    {
        $this->sudoStore->addPasswordHash(1, ' correct-password ');
        $this->sudoStore->addSession(10, 1, new \DateTimeImmutable('2026-01-01 01:00:00', new \DateTimeZone('UTC')));

        $response = $this->controller->verifySudo($this->operatorRequestWithBody('POST /api/admin/v1/auth/sudo', ['password' => ' correct-password ']));
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::OK, $body['code']);
    }

    public function testSameControllerRereadsBodyOnEveryRequest(): void
    {
        $this->sudoStore->addPasswordHash(1, 'correct-password');
        $this->sudoStore->addSession(10, 1, new \DateTimeImmutable('2026-01-01 01:00:00', new \DateTimeZone('UTC')));

        $first = $this->controller->verifySudo($this->operatorRequestWithBody('POST /api/admin/v1/auth/sudo', ['password' => 'wrong-password']));
        self::assertSame(403, $first->getStatusCode());
        $second = $this->controller->verifySudo($this->operatorRequestWithBody('POST /api/admin/v1/auth/sudo', ['password' => 'correct-password']));
        $body = json_decode((string) $second->rawBody(), true);

        self::assertSame(200, $second->getStatusCode());
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::OK, $body['code']);
    }

    public function testSudoThrottleReturns429WithRetryAfter(): void
    {
        $this->sudoStore->addPasswordHash(1, 'correct-password');
        $this->sudoStore->addSession(10, 1, new \DateTimeImmutable('2026-01-01 01:00:00', new \DateTimeZone('UTC')));
        $this->sudoStore->throttleLimited = true;

        $response = $this->controller->verifySudo($this->operatorRequestWithBody('POST /api/admin/v1/auth/sudo', ['password' => 'correct-password']));
        $body = json_decode((string) $response->rawBody(), true);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('17', $response->getHeader('Retry-After'));
        self::assertIsArray($body);
        self::assertSame(ErrorCodeRegistry::RATE_LIMITED, $body['code']);
    }

    private function requestAsOperator(): Request
    {
        Context::destroy();
        $request = new Request("DELETE /api/admin/v1/users/2/mfa HTTP/1.1\r\nHost: localhost\r\n\r\n");
        Context::reset(new ArrayObject([Request::class => $request], ArrayObject::ARRAY_AS_PROPS));
        $this->contexts->set(new RequestContext(new AuthenticatedUser('1', 1, 10), 'req-security-test'));

        return $request;
    }

    /** @param array<string, mixed> $body */
    private function operatorRequestWithBody(string $target, array $body): Request
    {
        Context::destroy();
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        [$method, $path] = explode(' ', $target, 2);
        $request = new Request(strtoupper($method) . ' ' . $path . " HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n\r\n" . $json);
        Context::reset(new ArrayObject([Request::class => $request], ArrayObject::ARRAY_AS_PROPS));
        $this->contexts->set(new RequestContext(new AuthenticatedUser('1', 1, 10), 'req-security-test'));

        return $request;
    }
}
