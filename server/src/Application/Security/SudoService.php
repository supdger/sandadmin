<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Security;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Security\MfaException;
use Sandadmin\Domain\Security\MfaPolicy;
use Sandadmin\Domain\Security\SecurityClock;
use Sandadmin\Domain\Security\SudoStore;
use Sandadmin\Domain\Security\SudoThrottledException;
use Sandadmin\Domain\Security\SudoVerificationException;

/**
 * sudo 再验证：口令校验 + 已启用双因素时的第二因子核销，窗口绑当前会话。
 *
 * @phpstan-type VerificationResult array{until: \DateTimeImmutable, scope: string}
 */
final class SudoService
{
    public const WINDOW_SECONDS = 600;

    public const REBIND_WINDOW_SECONDS = 180;

    private const ATTEMPT_LIMIT = 20;

    private const ATTEMPT_WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly SudoStore $store,
        private readonly MfaService $mfa,
        private readonly SecurityClock $clock,
    ) {
    }


    public function isRebindActive(int $userId, int $sessionId): bool
    {
        return $this->store->isRebindActive($userId, $sessionId, $this->clock->now());
    }

    /**
     * 校验通过返回窗口截止与范围；失败原因统一，不把口令或验证码写进日志/异常细节。
     *
     * @phpstan-return VerificationResult
     */
    public function verify(int $userId, int $sessionId, string $password, ?string $secondFactorCode): array
    {
        $throttle = $this->store->hitVerificationThrottle($userId, self::ATTEMPT_LIMIT, self::ATTEMPT_WINDOW_SECONDS);
        if (!$throttle->allowed) {
            throw new SudoThrottledException(max(1, $throttle->retryAfterSeconds));
        }
        $hash = $this->store->findPasswordHash($userId);
        if ($hash === null || $hash === '' || !password_verify($password, $hash)) {
            throw new SudoVerificationException();
        }
        $securityUser = $this->mfa->findUser($userId);
        if ($securityUser === null) {
            throw new UnauthenticatedException(ErrorText::detail('account_state_changed'));
        }
        if (MfaPolicy::decide($securityUser)->required && !$this->mfa->hasActiveCredential($userId)) {
            throw MfaException::enrollmentRequired();
        }

        $scope = 'general';
        $seconds = self::WINDOW_SECONDS;
        if ($this->mfa->hasActiveCredential($userId)) {
            $code = $secondFactorCode === null ? '' : trim($secondFactorCode);
            if ($code === '') {
                throw new SudoVerificationException();
            }
            if ($this->mfa->verifyTotp($userId, $code)) {
                $scope = 'general';
            } elseif ($this->mfa->verifyRecoveryCode($userId, $code)) {
                // 恢复码只允许进入短时重绑通道；general 门禁不认这个窗口。
                $scope = 'mfa_rebind';
                $seconds = self::REBIND_WINDOW_SECONDS;
            } else {
                throw new SudoVerificationException();
            }
        }

        $now = $this->clock->now();
        $until = $now->add(new \DateInterval('PT' . $seconds . 'S'));
        if (!$this->store->grantSudo($userId, $sessionId, $until, $now, $scope)) {
            throw new UnauthenticatedException(ErrorText::detail('session_invalidated'));
        }

        return ['until' => $until, 'scope' => $scope];
    }
}
