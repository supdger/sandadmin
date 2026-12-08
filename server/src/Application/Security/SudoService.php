<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Security;

use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Security\MfaException;
use Sandadmin\Domain\Security\MfaPolicy;
use Sandadmin\Domain\Security\SecurityClock;
use Sandadmin\Domain\Security\SudoStore;
use Sandadmin\Domain\Security\SudoThrottledException;
use Sandadmin\Domain\Security\SudoVerificationException;

/** sudo 再验证：口令校验 + 已启用双因素时的第二因子核销，窗口绑当前会话。 */
final class SudoService
{
    public const WINDOW_SECONDS = 600;

    private const ATTEMPT_LIMIT = 20;

    private const ATTEMPT_WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly SudoStore $store,
        private readonly MfaService $mfa,
        private readonly SecurityClock $clock,
    ) {
    }

    /** 校验通过返回窗口截止时刻；失败原因统一，不把口令或验证码写进日志/异常细节。 */
    public function verify(int $userId, int $sessionId, string $password, ?string $secondFactorCode): \DateTimeImmutable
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
            throw new UnauthenticatedException('账号状态已变化，请重新登录');
        }
        if (MfaPolicy::decide($securityUser)->required && !$this->mfa->hasActiveCredential($userId)) {
            throw MfaException::enrollmentRequired();
        }

        if ($this->mfa->hasActiveCredential($userId)) {
            if ($secondFactorCode === null || trim($secondFactorCode) === '' || !$this->mfa->verifySecondFactor($userId, $secondFactorCode)) {
                throw new SudoVerificationException();
            }
        }

        $now = $this->clock->now();
        $until = $now->add(new \DateInterval('PT' . self::WINDOW_SECONDS . 'S'));
        if (!$this->store->grantSudo($userId, $sessionId, $until, $now)) {
            throw new UnauthenticatedException('会话已失效，请重新登录');
        }

        return $until;
    }
}
