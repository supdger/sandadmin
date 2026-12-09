<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Security;

use Sandadmin\Domain\Security\MfaCredential;
use Sandadmin\Domain\Security\MfaStore;
use Sandadmin\Domain\Security\SecurityAuditEvent;
use Sandadmin\Domain\Security\SecurityUser;

final class FakeMfaStore implements MfaStore
{
    /** @var array<int, SecurityUser> */
    private array $users = [];

    /** @var array<int, MfaCredential> */
    private array $credentials = [];

    /** @var array<int, array<string, array{used: bool, revoked: bool}>> */
    private array $recoveryCodes = [];

    /** @var array<int, list<string>> */
    private array $permissions = [];

    /** @var array<int, true> */
    private array $superUsers = [];

    /** @var array<string, true> */
    private array $resetAllowed = [];

    /** @var list<SecurityAuditEvent> */
    public array $auditEvents = [];

    public function addUser(SecurityUser $user): void
    {
        $this->users[$user->id] = $user;
    }

    public function grantPermission(int $userId, string $permission): void
    {
        $this->permissions[$userId] ??= [];
        if (!in_array($permission, $this->permissions[$userId], true)) {
            $this->permissions[$userId][] = $permission;
        }
    }

    public function makeSuper(int $userId): void
    {
        $this->superUsers[$userId] = true;
    }

    public function userCan(int $userId, string $permission): bool
    {
        return isset($this->superUsers[$userId]) || in_array($permission, $this->permissions[$userId] ?? [], true);
    }

    public function allowReset(int $operatorId, int $targetUserId): void
    {
        $this->resetAllowed[$operatorId . ':' . $targetUserId] = true;
    }

    public function canResetMfa(int $operatorId, int $targetUserId): bool
    {
        return isset($this->resetAllowed[$operatorId . ':' . $targetUserId]);
    }

    public function findUser(int $userId): ?SecurityUser
    {
        return $this->users[$userId] ?? null;
    }

    public function findCredential(int $userId): ?MfaCredential
    {
        return $this->credentials[$userId] ?? null;
    }

    public function savePendingSecret(int $userId, string $secretCiphertext): void
    {
        $existing = $this->credentials[$userId] ?? null;
        if ($existing !== null && $existing->isActive()) {
            throw new \RuntimeException('已启用双因素凭据不允许覆盖');
        }
        $this->credentials[$userId] = new MfaCredential($userId, $secretCiphertext, null, null, $existing === null ? 1 : $existing->credentialVersion + 1);
    }

    public function replaceActiveSecret(int $userId, string $secretCiphertext, int $credentialVersion, int $sessionId, \DateTimeImmutable $expireTime): bool
    {
        $existing = $this->credentials[$userId] ?? null;
        if ($existing === null || !$existing->isActive() || $existing->credentialVersion !== $credentialVersion) {
            return false;
        }
        $this->credentials[$userId] = new MfaCredential(
            $userId,
            $existing->secretCiphertext,
            $existing->confirmedTime,
            $existing->lastTotpCounter,
            $credentialVersion + 1,
            $secretCiphertext,
            $sessionId,
            $expireTime,
        );

        return true;
    }

    public function confirmCredential(int $userId, int $totpCounter, int $credentialVersion, array $recoveryDigests, ?SecurityAuditEvent $auditEvent = null, ?int $sessionId = null): bool
    {
        $existing = $this->credentials[$userId] ?? null;
        if ($existing === null || $existing->credentialVersion !== $credentialVersion) {
            return false;
        }
        $secret = $existing->secretCiphertext;
        $version = $existing->credentialVersion;
        if ($existing->isActive()) {
            if (!$existing->hasRebindCandidate()
                || $existing->pendingSecretCiphertext === null
                || $existing->pendingSessionId !== $sessionId
                || $existing->pendingExpireTime === null) {
                return false;
            }
            $secret = $existing->pendingSecretCiphertext;
            $version++;
        }
        if ($existing->lastTotpCounter !== null && $existing->lastTotpCounter >= $totpCounter) {
            return false;
        }
        $this->credentials[$userId] = new MfaCredential(
            $userId,
            $secret,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $totpCounter,
            $version,
        );
        $this->replaceRecoveryCodes($userId, $recoveryDigests);
        if ($auditEvent !== null) {
            $this->auditEvents[] = $auditEvent;
        }

        return true;
    }

    public function consumeTotpCounter(int $userId, int $totpCounter, int $credentialVersion): bool
    {
        $existing = $this->credentials[$userId] ?? null;
        if ($existing === null || !$existing->isActive() || $existing->credentialVersion !== $credentialVersion) {
            return false;
        }
        if ($existing->lastTotpCounter !== null && $existing->lastTotpCounter >= $totpCounter) {
            return false;
        }
        $this->credentials[$userId] = new MfaCredential(
            $userId,
            $existing->secretCiphertext,
            $existing->confirmedTime,
            $totpCounter,
            $existing->credentialVersion,
            $existing->pendingSecretCiphertext,
            $existing->pendingSessionId,
            $existing->pendingExpireTime,
        );

        return true;
    }

    public function replaceRecoveryCodes(int $userId, array $digests, ?SecurityAuditEvent $auditEvent = null): void
    {
        $states = $this->recoveryCodes[$userId] ?? [];
        foreach ($states as $digest => $state) {
            if (!$state['used'] && !$state['revoked']) {
                $states[$digest]['revoked'] = true;
            }
        }
        foreach ($digests as $digest) {
            $states[$digest] = ['used' => false, 'revoked' => false];
        }
        $this->recoveryCodes[$userId] = $states;
        if ($auditEvent !== null) {
            $this->auditEvents[] = $auditEvent;
        }
    }

    public function consumeRecoveryCode(int $userId, string $digest): bool
    {
        $state = $this->recoveryCodes[$userId][$digest] ?? null;
        if ($state === null || $state['used'] || $state['revoked']) {
            return false;
        }
        $this->recoveryCodes[$userId][$digest]['used'] = true;

        return true;
    }

    public function countActiveRecoveryCodes(int $userId): int
    {
        $count = 0;
        foreach ($this->recoveryCodes[$userId] ?? [] as $state) {
            if (!$state['used'] && !$state['revoked']) {
                $count++;
            }
        }

        return $count;
    }

    public function resetMfa(int $userId, ?SecurityAuditEvent $auditEvent = null): void
    {
        unset($this->credentials[$userId]);
        $states = $this->recoveryCodes[$userId] ?? [];
        foreach ($states as $digest => $state) {
            if (!$state['used'] && !$state['revoked']) {
                $states[$digest]['revoked'] = true;
            }
        }
        $this->recoveryCodes[$userId] = $states;
        if ($auditEvent !== null) {
            $this->auditEvents[] = $auditEvent;
        }
    }
}
