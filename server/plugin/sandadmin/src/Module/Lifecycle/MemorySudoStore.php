<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/** 内存版二次验证存储，供单元测试与离线验证使用。 */
final class MemorySudoStore implements SudoStore
{
    /** @var array<string, array<string, mixed>> */
    private array $challenges = [];

    /** @var array<string, array<string, mixed>> */
    private array $approvals = [];

    /** @var array<string, array{count: int, window_start: int}> */
    private array $failures = [];

    public function saveChallenge(string $challengeId, array $record, \DateTimeImmutable $expiresAt): void
    {
        $record['expires_at'] = $expiresAt->format(DATE_ATOM);
        $this->challenges[$challengeId] = $record;
    }

    public function findChallenge(string $challengeId): ?array
    {
        return $this->challenges[$challengeId] ?? null;
    }

    public function consumeChallenge(string $challengeId, \DateTimeImmutable $consumedAt): bool
    {
        $record = $this->challenges[$challengeId] ?? null;
        if (!is_array($record) || ($record['consumed_at'] ?? null) !== null) {
            return false;
        }
        $record['consumed_at'] = $consumedAt->format(DATE_ATOM);
        $this->challenges[$challengeId] = $record;

        return true;
    }

    public function saveApproval(string $tokenHash, array $record, \DateTimeImmutable $expiresAt): void
    {
        $record['expires_at'] = $expiresAt->format(DATE_ATOM);
        $this->approvals[$tokenHash] = $record;
    }

    public function findApproval(string $tokenHash): ?array
    {
        return $this->approvals[$tokenHash] ?? null;
    }

    public function consumeApproval(string $tokenHash, \DateTimeImmutable $consumedAt): bool
    {
        $record = $this->approvals[$tokenHash] ?? null;
        if (!is_array($record) || ($record['consumed_at'] ?? null) !== null) {
            return false;
        }
        $record['consumed_at'] = $consumedAt->format(DATE_ATOM);
        $this->approvals[$tokenHash] = $record;

        return true;
    }

    public function recordFailure(string $scopeKey, int $maxAttempts, int $windowSeconds, \DateTimeImmutable $now): bool
    {
        $timestamp = $now->getTimestamp();
        $current = $this->failures[$scopeKey] ?? ['count' => 0, 'window_start' => $timestamp];
        if ($timestamp - $current['window_start'] >= $windowSeconds) {
            $current = ['count' => 0, 'window_start' => $timestamp];
        }
        $current['count']++;
        $this->failures[$scopeKey] = $current;

        return $current['count'] <= max(1, $maxAttempts);
    }

    public function resetFailures(string $scopeKey): void
    {
        unset($this->failures[$scopeKey]);
    }
}
