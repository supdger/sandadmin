<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Security;

use Sandadmin\Domain\Security\MfaException;
use Sandadmin\Domain\Security\MfaPolicy;
use Sandadmin\Domain\Security\MfaStore;
use Sandadmin\Domain\Security\RecoveryCode;
use Sandadmin\Domain\Security\SecurityAuditEvent;
use Sandadmin\Domain\Security\SecurityClock;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Crypto\Crypto;

/**
 * 平台后台 TOTP 双因素用例。密钥解密只在校验瞬间进行；
 * 方法不记录日志，异常文案也不回显密钥、验证码或恢复码。
 */
final class MfaService
{
    private const ISSUER = 'SandAdmin';

    public function __construct(
        private readonly MfaStore $store,
        private readonly Crypto $crypto,
        private readonly SecurityClock $clock,
    ) {
    }

    public function findUser(int $userId): ?SecurityUser
    {
        return $this->store->findUser($userId);
    }

    /** @return array{enabled: bool, pending_enrollment: bool, required: bool, required_reason: ?string, must_enroll_mfa: bool, available_methods: list<string>, recovery_codes_left: int} */
    public function status(SecurityUser $user): array
    {
        $credential = $this->store->findCredential($user->id);
        $enabled = $credential !== null && $credential->isActive();
        $policy = MfaPolicy::decide($user);

        return [
            'enabled' => $enabled,
            'pending_enrollment' => $credential !== null && (!$credential->isActive() || $credential->hasRebindCandidate()),
            'required' => $policy->required,
            'required_reason' => $policy->required ? $policy->reason : null,
            'must_enroll_mfa' => $policy->mustEnroll($enabled),
            'available_methods' => $enabled ? ['totp', 'recovery_code'] : [],
            'recovery_codes_left' => $enabled ? $this->store->countActiveRecoveryCodes($user->id) : 0,
        ];
    }

    /** @return array{secret: string, otpauth_url: string} 明文密钥只在本响应出现一次 */
    public function startEnrollment(SecurityUser $user): array
    {
        $credential = $this->store->findCredential($user->id);
        if ($credential !== null && $credential->isActive()) {
            throw MfaException::alreadyEnabled();
        }
        $secret = Totp::generateSecret();
        $this->store->savePendingSecret($user->id, $this->crypto->encrypt($secret));

        return [
            'secret' => $secret,
            'otpauth_url' => Totp::otpauthUrl($secret, self::ISSUER, $user->accountName),
        ];
    }

    /** @return array{secret: string, otpauth_url: string} 只在短时受限重绑状态中调用 */
    public function startRebindEnrollment(SecurityUser $user, int $sessionId): array
    {
        $credential = $this->store->findCredential($user->id);
        if ($credential === null || !$credential->isActive()) {
            throw MfaException::notEnabled();
        }
        $secret = Totp::generateSecret();
        $expireTime = $this->clock->now()->add(new \DateInterval('PT' . SudoService::REBIND_WINDOW_SECONDS . 'S'));
        if (!$this->store->replaceActiveSecret($user->id, $this->crypto->encrypt($secret), $credential->credentialVersion, $sessionId, $expireTime)) {
            throw MfaException::invalidCode();
        }

        return [
            'secret' => $secret,
            'otpauth_url' => Totp::otpauthUrl($secret, self::ISSUER, $user->accountName),
        ];
    }

    /** @return array{enabled: true, recovery_codes: list<string>} 恢复码只在本响应出现一次 */
    public function confirmEnrollment(int $userId, string $code, ?SecurityAuditEvent $auditEvent = null, ?int $sessionId = null): array
    {
        $credential = $this->store->findCredential($userId);
        if ($credential === null) {
            throw MfaException::notEnabled();
        }
        $candidateSecret = $credential->secretCiphertext;
        if ($credential->isActive()) {
            if (!$credential->hasRebindCandidate() || $credential->pendingSecretCiphertext === null) {
                throw MfaException::alreadyEnabled();
            }
            if ($credential->pendingExpireTime === null || $credential->pendingExpireTime <= $this->clock->now()) {
                throw MfaException::invalidCode();
            }
            $candidateSecret = $credential->pendingSecretCiphertext;
        }
        $counter = Totp::matchingCounter(
            $this->crypto->decrypt($candidateSecret),
            $code,
            $this->clock->now()->getTimestamp(),
        );
        if ($counter === null) {
            throw MfaException::invalidCode();
        }
        $codes = RecoveryCode::generateBatch();
        if (!$this->store->confirmCredential($userId, $counter, $credential->credentialVersion, RecoveryCode::digests($codes), $auditEvent, $sessionId)) {
            throw MfaException::invalidCode();
        }

        return ['enabled' => true, 'recovery_codes' => $codes];
    }

    public function userCan(int $userId, string $permission): bool
    {
        return $this->store->userCan($userId, $permission);
    }

    public function canResetMfa(int $operatorId, int $targetUserId): bool
    {
        return $this->store->canResetMfa($operatorId, $targetUserId);
    }

    public function hasActiveCredential(int $userId): bool
    {
        $credential = $this->store->findCredential($userId);

        return $credential !== null && $credential->isActive();
    }

    /** TOTP 或恢复码二因子核销；任一方式都原子单次消费。 */
    public function verifySecondFactor(int $userId, string $code): bool
    {
        if ($this->verifyTotp($userId, $code)) {
            return true;
        }
        $digest = RecoveryCode::digest($code);
        if ($digest === null) {
            return false;
        }

        return $this->store->consumeRecoveryCode($userId, $digest);
    }

    /** 只核销恢复码；调用方决定这张码能不能进入受限重绑状态。 */
    public function verifyRecoveryCode(int $userId, string $code): bool
    {
        $digest = RecoveryCode::digest($code);
        if ($digest === null) {
            return false;
        }

        return $this->store->consumeRecoveryCode($userId, $digest);
    }

    /** 只接受 TOTP；恢复码不能用来再生成恢复码，避免最后一张码自我续期。 */
    public function verifyTotp(int $userId, string $code): bool
    {
        $credential = $this->store->findCredential($userId);
        if ($credential === null || !$credential->isActive()) {
            return false;
        }
        $counter = Totp::matchingCounter(
            $this->crypto->decrypt($credential->secretCiphertext),
            $code,
            $this->clock->now()->getTimestamp(),
        );
        if ($counter === null) {
            return false;
        }

        return $this->store->consumeTotpCounter($userId, $counter, $credential->credentialVersion);
    }

    /** @return array{recovery_codes: list<string>} 新码只在本响应出现一次；路由 sudo 窗口就是本操作再验证。 */
    public function regenerateRecoveryCodes(int $userId, ?SecurityAuditEvent $auditEvent = null): array
    {
        $credential = $this->store->findCredential($userId);
        if ($credential === null || !$credential->isActive()) {
            throw MfaException::notEnabled();
        }
        $codes = RecoveryCode::generateBatch();
        $this->store->replaceRecoveryCodes($userId, RecoveryCode::digests($codes), $auditEvent);

        return ['recovery_codes' => $codes];
    }

    /** 普通账号可选关闭；管理员与受角色约束账号由策略拒绝。路由 sudo 窗口就是本操作再验证。 */
    public function disable(SecurityUser $user, ?SecurityAuditEvent $auditEvent = null): void
    {
        $credential = $this->store->findCredential($user->id);
        if ($credential === null || !$credential->isActive()) {
            throw MfaException::notEnabled();
        }
        if (MfaPolicy::decide($user)->required) {
            throw MfaException::required();
        }
        $this->store->resetMfa($user->id, $auditEvent);
    }

    /** 管理面重置用例；调用方必须先完成权限与 sudo 判定。 */
    public function resetMfa(int $userId, ?SecurityAuditEvent $auditEvent = null): void
    {
        $this->store->resetMfa($userId, $auditEvent);
    }
}
