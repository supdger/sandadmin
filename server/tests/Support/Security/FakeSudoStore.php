<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Security;

use Sandadmin\Domain\Security\RateLimitDecision;
use Sandadmin\Domain\Security\SudoStore;

final class FakeSudoStore implements SudoStore
{
    /** @var array<int, string> */
    private array $passwordHashes = [];

    /** @var array<int, array{user_id: int, expires_at: \DateTimeImmutable, revoked: bool, sudo_until: ?\DateTimeImmutable, sudo_scope: ?string}> */
    private array $sessions = [];

    public function addPasswordHash(int $userId, string $password): void
    {
        $this->passwordHashes[$userId] = password_hash($password, PASSWORD_ARGON2ID);
    }

    public function addSession(int $sessionId, int $userId, \DateTimeImmutable $expiresAt, bool $revoked = false): void
    {
        $this->sessions[$sessionId] = [
            'user_id' => $userId,
            'expires_at' => $expiresAt,
            'revoked' => $revoked,
            'sudo_until' => null,
            'sudo_scope' => null,
        ];
    }

    public function findPasswordHash(int $userId): ?string
    {
        return $this->passwordHashes[$userId] ?? null;
    }

    public function isSudoActive(int $userId, int $sessionId, \DateTimeImmutable $now): bool
    {
        $session = $this->sessions[$sessionId] ?? null;

        return $session !== null
            && $session['user_id'] === $userId
            && !$session['revoked']
            && $session['expires_at'] > $now
            && $session['sudo_scope'] === 'general'
            && $session['sudo_until'] !== null
            && $session['sudo_until'] > $now;
    }

    public function grantSudo(int $userId, int $sessionId, \DateTimeImmutable $until, \DateTimeImmutable $now, string $scope): bool
    {
        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session['user_id'] !== $userId || $session['revoked'] || $session['expires_at'] <= $now) {
            return false;
        }
        $this->sessions[$sessionId]['sudo_until'] = $until;
        $this->sessions[$sessionId]['sudo_scope'] = $scope;

        return true;
    }

    public function isRebindActive(int $userId, int $sessionId, \DateTimeImmutable $now): bool
    {
        $session = $this->sessions[$sessionId] ?? null;

        return $session !== null
            && $session['user_id'] === $userId
            && !$session['revoked']
            && $session['expires_at'] > $now
            && $session['sudo_scope'] === 'mfa_rebind'
            && $session['sudo_until'] !== null
            && $session['sudo_until'] > $now;
    }

    public bool $throttleLimited = false;

    public int $throttleHits = 0;

    public function hitVerificationThrottle(int $userId, int $limit, int $windowSeconds): RateLimitDecision
    {
        $this->throttleHits++;

        return new RateLimitDecision(!$this->throttleLimited, $this->throttleLimited ? 17 : 0);
    }

    /** 测试读取用：确认窗口确实写到指定会话。 */
    public function sudoUntil(int $sessionId): ?\DateTimeImmutable
    {
        return $this->sessions[$sessionId]['sudo_until'] ?? null;
    }
}
