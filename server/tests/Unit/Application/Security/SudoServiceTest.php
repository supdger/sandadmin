<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Application\Security\SudoService;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Security\MfaException;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Domain\Security\SudoThrottledException;
use Sandadmin\Domain\Security\SudoVerificationException;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Tests\Support\Security\FakeMfaStore;
use Sandadmin\Tests\Support\Security\FakeSudoStore;
use Sandadmin\Tests\Support\Security\FixedSecurityClock;

final class SudoServiceTest extends TestCase
{
    private const NOW = 1700000100;

    private FakeMfaStore $mfaStore;

    private FakeSudoStore $sudoStore;

    private FixedSecurityClock $clock;

    private MfaService $mfa;

    private SudoService $service;

    protected function setUp(): void
    {
        $this->mfaStore = new FakeMfaStore();
        $this->sudoStore = new FakeSudoStore();
        $this->clock = new FixedSecurityClock((new \DateTimeImmutable('@' . self::NOW))->setTimezone(new \DateTimeZone('UTC')));
        $key = base64_encode(str_repeat('k', 32));
        $crypto = new Crypto(EnvKeyProvider::fromSpec('v1=' . $key, ''));
        $this->mfa = new MfaService($this->mfaStore, $crypto, $this->clock);
        $this->service = new SudoService($this->sudoStore, $this->mfa, $this->clock);
        $this->mfaStore->addUser(new SecurityUser(1, 'user1', false, false));
        $this->sudoStore->addPasswordHash(1, 'correct-password');
        $this->sudoStore->addSession(10, 1, $this->clock->now()->add(new \DateInterval('PT2H')));
    }

    public function testPasswordOnlyAccountGetsTenMinuteWindowBoundToSession(): void
    {
        $until = $this->service->verify(1, 10, 'correct-password', null);

        self::assertSame(self::NOW + 600, $until['until']->getTimestamp());
        self::assertSame('general', $until['scope']);
        self::assertTrue($this->sudoStore->isSudoActive(1, 10, $this->clock->now()));
        self::assertFalse($this->sudoStore->isSudoActive(1, 11, $this->clock->now()));
    }

    public function testWrongPasswordIsRejectedWithoutGrantingWindow(): void
    {
        $this->expectException(SudoVerificationException::class);

        try {
            $this->service->verify(1, 10, 'wrong-password', null);
        } finally {
            self::assertNull($this->sudoStore->sudoUntil(10));
        }
    }

    public function testRequiredAccountMustEnrollMfaBeforeSudo(): void
    {
        $this->mfaStore->addUser(new SecurityUser(1, 'admin', true, false));

        try {
            $this->service->verify(1, 10, 'correct-password', null);
            self::fail('未完成强制绑定的管理员不应进入 sudo');
        } catch (MfaException $error) {
            self::assertSame(ErrorCodeRegistry::MFA_ENROLLMENT_REQUIRED, $error->errorCode());
        }
        self::assertNull($this->sudoStore->sudoUntil(10));
    }

    public function testPasswordOnlyCannotEscalateWhileOptionalMfaRebindIsPending(): void
    {
        $secret = $this->enroll(1);
        $user = new SecurityUser(1, 'user1', false, false);
        $this->mfa->startRebindEnrollment($user, 10);

        try {
            $this->service->verify(1, 10, 'correct-password', null);
            self::fail('重绑候选存在期间不能只凭密码拿到 general sudo');
        } catch (SudoVerificationException) {
        }
        self::assertNull($this->sudoStore->sudoUntil(10));
        $this->clock->advanceSeconds(30);
        self::assertTrue($this->mfa->verifyTotp(1, Totp::codeAt($secret, $this->clock->now()->getTimestamp())));
    }

    public function testMfaAccountMustProvideFreshSecondFactorAndCannotReplayIt(): void
    {
        $secret = $this->enroll(1);
        $this->clock->advanceSeconds(30);
        $code = Totp::codeAt($secret, $this->clock->now()->getTimestamp());

        try {
            $this->service->verify(1, 10, 'correct-password', null);
            self::fail('已启用双因素时缺少第二因子不应通过');
        } catch (SudoVerificationException) {
        }

        $until = $this->service->verify(1, 10, 'correct-password', $code);
        self::assertSame($this->clock->now()->getTimestamp() + 600, $until['until']->getTimestamp());
        self::assertSame('general', $until['scope']);
        $this->expectException(SudoVerificationException::class);
        $this->service->verify(1, 10, 'correct-password', $code);
    }

    public function testRecoveryCodeGetsOnlyShortRebindWindowAndWorksOnce(): void
    {
        [, $codes] = $this->enrollWithCodes(1);

        $verification = $this->service->verify(1, 10, 'correct-password', $codes[0]);
        self::assertSame(self::NOW + 180, $verification['until']->getTimestamp());
        self::assertSame('mfa_rebind', $verification['scope']);
        self::assertFalse($this->sudoStore->isSudoActive(1, 10, $this->clock->now()));
        self::assertTrue($this->sudoStore->isRebindActive(1, 10, $this->clock->now()));
        $this->expectException(SudoVerificationException::class);
        $this->service->verify(1, 10, 'correct-password', $codes[0]);
    }

    public function testAccountThrottleStopsDistributedVerificationAttempts(): void
    {
        $this->sudoStore->throttleLimited = true;

        try {
            $this->service->verify(1, 10, 'correct-password', null);
            self::fail('账号维度超限时不应继续校验口令');
        } catch (SudoThrottledException $error) {
            self::assertSame(ErrorCodeRegistry::RATE_LIMITED, $error->errorCode());
            self::assertSame(17, $error->retryAfterSeconds);
        }
        self::assertSame(1, $this->sudoStore->throttleHits);
        self::assertNull($this->sudoStore->sudoUntil(10));
    }

    public function testRevokedOrExpiredSessionCannotReceiveWindow(): void
    {
        $this->sudoStore->addSession(11, 1, $this->clock->now()->add(new \DateInterval('PT2H')), true);
        $this->sudoStore->addSession(12, 1, $this->clock->now()->sub(new \DateInterval('PT1S')));

        try {
            $this->service->verify(1, 11, 'correct-password', null);
            self::fail('吊销会话不应通过');
        } catch (UnauthenticatedException) {
        }
        try {
            $this->service->verify(1, 12, 'correct-password', null);
            self::fail('过期会话不应通过');
        } catch (UnauthenticatedException) {
        }

        self::assertNull($this->sudoStore->sudoUntil(11));
        self::assertNull($this->sudoStore->sudoUntil(12));
    }

    private function enroll(int $userId): string
    {
        return $this->enrollWithCodes($userId)[0];
    }

    /** @return array{0: string, 1: list<string>} */
    private function enrollWithCodes(int $userId): array
    {
        $user = new SecurityUser($userId, 'user' . $userId, false, false);
        $this->mfaStore->addUser($user);
        $secret = $this->mfa->startEnrollment($user)['secret'];
        $result = $this->mfa->confirmEnrollment($userId, Totp::codeAt($secret, $this->clock->now()->getTimestamp()));

        return [$secret, $result['recovery_codes']];
    }
}
