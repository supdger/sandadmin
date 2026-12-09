<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Security;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Security\MfaException;
use Sandadmin\Domain\Security\SecurityAuditEvent;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Tests\Support\Security\FakeMfaStore;
use Sandadmin\Tests\Support\Security\FixedSecurityClock;

final class MfaServiceTest extends TestCase
{
    private const NOW = 1700000100;

    private FakeMfaStore $store;

    private Crypto $crypto;

    private FixedSecurityClock $clock;

    private MfaService $service;

    protected function setUp(): void
    {
        $this->store = new FakeMfaStore();
        $key = base64_encode(str_repeat('k', 32));
        $this->crypto = new Crypto(EnvKeyProvider::fromSpec('v1=' . $key, ''));
        $this->clock = new FixedSecurityClock((new \DateTimeImmutable('@' . self::NOW))->setTimezone(new \DateTimeZone('UTC')));
        $this->service = new MfaService($this->store, $this->crypto, $this->clock);
    }

    public function testEnrollmentStoresOnlyEncryptedSecret(): void
    {
        $user = $this->addUser(1, false, false);
        $enrollment = $this->service->startEnrollment($user);
        $credential = $this->store->findCredential(1);

        self::assertNotNull($credential);
        self::assertStringNotContainsString($enrollment['secret'], $credential->secretCiphertext);
        self::assertNotSame($enrollment['secret'], $credential->secretCiphertext);
        self::assertSame($enrollment['secret'], $this->crypto->decrypt($credential->secretCiphertext));
        self::assertStringContainsString($enrollment['secret'], $enrollment['otpauth_url']);
    }

    public function testConfirmEnablesMfaAndFirstTotpCannotBeReplayed(): void
    {
        $user = $this->addUser(1, false, false);
        $secret = $this->service->startEnrollment($user)['secret'];
        $code = Totp::codeAt($secret, self::NOW);

        $result = $this->service->confirmEnrollment(1, $code);

        self::assertCount(10, $result['recovery_codes']);
        self::assertSame(10, $this->service->status($user)['recovery_codes_left']);
        self::assertFalse($this->service->verifyTotp(1, $code));
    }

    public function testExpiredTotpIsRejected(): void
    {
        $user = $this->addUser(1, false, false);
        $secret = $this->service->startEnrollment($user)['secret'];
        $expiredCode = Totp::codeAt($secret, self::NOW);
        $this->clock->advanceSeconds(90);

        try {
            $this->service->confirmEnrollment(1, $expiredCode);
            self::fail('过期验证码不应通过');
        } catch (MfaException $error) {
            self::assertSame(ErrorCodeRegistry::MFA_CODE_INVALID, $error->errorCode());
            self::assertStringNotContainsString($expiredCode, $error->getMessage());
            self::assertStringNotContainsString($secret, $error->getMessage());
        }
    }

    public function testRecoveryCodeCanBeConsumedOnlyOnce(): void
    {
        [, $codes] = $this->enroll(1);
        $code = $codes[0];

        self::assertTrue($this->service->verifySecondFactor(1, strtolower($code)));
        self::assertFalse($this->service->verifySecondFactor(1, $code));
        self::assertSame(9, $this->store->countActiveRecoveryCodes(1));
    }

    public function testRecoveryCodeResetRevokesOldCodes(): void
    {
        [, $oldCodes] = $this->enroll(1);

        $replacementCodes = $this->service->regenerateRecoveryCodes(1)['recovery_codes'];

        self::assertCount(10, $replacementCodes);
        self::assertFalse($this->service->verifySecondFactor(1, $oldCodes[0]));
        self::assertTrue($this->service->verifySecondFactor(1, $replacementCodes[0]));
    }

    public function testAdminCannotDisableButOptionalOrdinaryAccountCan(): void
    {
        $this->enroll(1, true, false);
        $admin = new SecurityUser(1, 'admin', true, false);

        try {
            $this->service->disable($admin);
            self::fail('管理员不应能关闭强制双因素');
        } catch (MfaException $error) {
            self::assertSame(ErrorCodeRegistry::MFA_REQUIRED, $error->errorCode());
        }

        $this->enroll(3, false, true);
        $roleBound = new SecurityUser(3, 'operator', false, true);
        try {
            $this->service->disable($roleBound);
            self::fail('受角色约束账号不应能关闭强制双因素');
        } catch (MfaException $error) {
            self::assertSame(ErrorCodeRegistry::MFA_REQUIRED, $error->errorCode());
        }

        [, $ordinaryCodes] = $this->enroll(2, false, false);
        $ordinary = new SecurityUser(2, 'viewer', false, false);
        $this->service->disable($ordinary);

        self::assertNull($this->store->findCredential(2));
        self::assertFalse($this->service->verifySecondFactor(2, $ordinaryCodes[0]));
    }

    public function testRebindKeepsOldFactorAndOnlyInitiatingSessionCanAtomicallyReplaceIt(): void
    {
        [$oldSecret] = $this->enroll(1);
        $user = new SecurityUser(1, 'user1', false, false);
        $oldCredential = $this->store->findCredential(1);
        self::assertNotNull($oldCredential);

        $replacement = $this->service->startRebindEnrollment($user, 10)['secret'];
        $candidate = $this->store->findCredential(1);
        self::assertNotNull($candidate);
        self::assertSame($oldCredential->secretCiphertext, $candidate->secretCiphertext);
        self::assertNotNull($candidate->pendingSecretCiphertext);
        self::assertSame(10, $candidate->pendingSessionId);
        self::assertSame(self::NOW + 180, $candidate->pendingExpireTime?->getTimestamp());
        self::assertNotSame($oldSecret, $replacement);

        $binary = Totp::base32Decode($replacement);
        self::assertNotNull($binary);
        $code = Totp::codeForCounter($binary, intdiv(self::NOW, Totp::PERIOD_SECONDS) + 1);
        try {
            $this->service->confirmEnrollment(1, $code, null, 11);
            self::fail('非发起会话不应完成重绑');
        } catch (MfaException $error) {
            self::assertSame(ErrorCodeRegistry::MFA_CODE_INVALID, $error->errorCode());
        }
        $stillOld = $this->store->findCredential(1);
        self::assertNotNull($stillOld);
        self::assertSame($oldCredential->secretCiphertext, $stillOld->secretCiphertext);

        $this->service->confirmEnrollment(1, $code, null, 10);
        $replaced = $this->store->findCredential(1);
        self::assertNotNull($replaced);
        self::assertSame($candidate->pendingSecretCiphertext, $replaced->secretCiphertext);
        self::assertNull($replaced->pendingSecretCiphertext);
    }

    public function testExpiredRebindCandidateIsRejected(): void
    {
        $this->enroll(1);
        $user = new SecurityUser(1, 'user1', false, false);
        $replacement = $this->service->startRebindEnrollment($user, 10)['secret'];
        $this->clock->advanceSeconds(181);

        try {
            $this->service->confirmEnrollment(1, Totp::codeAt($replacement, $this->clock->now()->getTimestamp()), null, 10);
            self::fail('超过重绑短窗的候选密钥不应确认');
        } catch (MfaException $error) {
            self::assertSame(ErrorCodeRegistry::MFA_CODE_INVALID, $error->errorCode());
        }
    }

    public function testSuccessfulMfaChangesCarryAuditEventIntoStoreTransaction(): void
    {
        $user = $this->addUser(1, false, false);
        $event = new SecurityAuditEvent(1, 'user1', 'mfa-enroll', '绑定并启用了双因素', 1, 'user1', 'req-1', null, null);
        $secret = $this->service->startEnrollment($user)['secret'];

        $this->service->confirmEnrollment(1, Totp::codeAt($secret, self::NOW), $event);
        $this->service->regenerateRecoveryCodes(1, $event);
        $this->service->disable($user, $event);

        self::assertCount(3, $this->store->auditEvents);
        self::assertSame($event, $this->store->auditEvents[0]);
        self::assertSame($event, $this->store->auditEvents[1]);
        self::assertSame($event, $this->store->auditEvents[2]);
    }

    public function testStatusReportsPolicyDifference(): void
    {
        $admin = $this->addUser(1, true, false);
        $ordinary = $this->addUser(2, false, false);
        $roleBound = $this->addUser(3, false, true);

        self::assertTrue($this->service->status($admin)['must_enroll_mfa']);
        self::assertFalse($this->service->status($ordinary)['must_enroll_mfa']);
        self::assertTrue($this->service->status($roleBound)['must_enroll_mfa']);
    }

    private function addUser(int $id, bool $isAdmin, bool $roleRequiresMfa): SecurityUser
    {
        $user = new SecurityUser($id, 'user' . $id, $isAdmin, $roleRequiresMfa);
        $this->store->addUser($user);

        return $user;
    }

    /** @return array{0: string, 1: list<string>} */
    private function enroll(int $userId, bool $isAdmin = false, bool $roleRequiresMfa = false): array
    {
        $user = $this->addUser($userId, $isAdmin, $roleRequiresMfa);
        $secret = $this->service->startEnrollment($user)['secret'];
        $result = $this->service->confirmEnrollment($userId, Totp::codeAt($secret, $this->clock->now()->getTimestamp()));

        return [$secret, $result['recovery_codes']];
    }
}
