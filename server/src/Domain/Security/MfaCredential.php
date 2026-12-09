<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 当前 TOTP 凭据；secret_ciphertext 是加密密文，任何日志与响应都不得输出。 */
final readonly class MfaCredential
{
    public function __construct(
        public int $userId,
        public string $secretCiphertext,
        public ?\DateTimeImmutable $confirmedTime,
        public ?int $lastTotpCounter,
        public int $credentialVersion = 1,
        public ?string $pendingSecretCiphertext = null,
        public ?int $pendingSessionId = null,
        public ?\DateTimeImmutable $pendingExpireTime = null,
    ) {
        if ($this->userId <= 0) {
            throw new \InvalidArgumentException('userId 必须大于 0');
        }
        if ($this->secretCiphertext === '') {
            throw new \InvalidArgumentException('TOTP 密文不能为空');
        }
        if ($this->lastTotpCounter !== null && $this->lastTotpCounter < 0) {
            throw new \InvalidArgumentException('TOTP 时间步不能为负');
        }
        if ($this->credentialVersion < 1) {
            throw new \InvalidArgumentException('凭据版本必须大于 0');
        }
        $pendingParts = ($this->pendingSecretCiphertext !== null ? 1 : 0)
            + ($this->pendingSessionId !== null ? 1 : 0)
            + ($this->pendingExpireTime !== null ? 1 : 0);
        if ($pendingParts !== 0 && $pendingParts !== 3) {
            throw new \InvalidArgumentException('重绑候选密钥必须同时带密文、会话与期限');
        }
        if ($this->pendingSecretCiphertext === '') {
            throw new \InvalidArgumentException('重绑候选密钥密文不能为空');
        }
        if ($this->pendingSessionId !== null && $this->pendingSessionId <= 0) {
            throw new \InvalidArgumentException('重绑候选会话必须大于 0');
        }
    }

    public function isActive(): bool
    {
        return $this->confirmedTime !== null;
    }

    public function hasRebindCandidate(): bool
    {
        return $this->isActive() && $this->pendingSecretCiphertext !== null;
    }
}
