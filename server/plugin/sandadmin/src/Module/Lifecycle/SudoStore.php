<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/** 二次验证挑战与一次性审批凭据的持久化接口。 */
interface SudoStore
{
    /**
     * @param array<string, mixed> $record
     */
    public function saveChallenge(string $challengeId, array $record, \DateTimeImmutable $expiresAt): void;

    /**
     * 原子读取并标记挑战为已消费；调用前已完成凭据校验或检查状态。
     *
     * @return array<string, mixed>|null
     */
    public function findChallenge(string $challengeId): ?array;

    /**
     * 原子标记挑战已消费；若已被消费则返回 false。
     */
    public function consumeChallenge(string $challengeId, \DateTimeImmutable $consumedAt): bool;

    /**
     * 保存审批凭据（键为 sudo_token 的 SHA-256 摘要，不存明文）。
     *
     * @param array<string, mixed> $record
     */
    public function saveApproval(string $tokenHash, array $record, \DateTimeImmutable $expiresAt): void;

    /**
     * 读取审批凭据记录。
     *
     * @return array<string, mixed>|null
     */
    public function findApproval(string $tokenHash): ?array;

    /**
     * 原子标记审批凭据已消费；若已被消费则返回 false。
     */
    public function consumeApproval(string $tokenHash, \DateTimeImmutable $consumedAt): bool;

    /**
     * 原子记录一次失败并判断仍未超过窗口上限；存储故障必须向上失败，调用方 fail-closed。
     */
    public function recordFailure(string $scopeKey, int $maxAttempts, int $windowSeconds, \DateTimeImmutable $now): bool;

    /** 验证成功后清空该主体/会话/来源的失败窗口。 */
    public function resetFailures(string $scopeKey): void;
}
