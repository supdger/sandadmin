<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** sudo 再验证持久化端口；窗口只写会话行，机器令牌没有会话行天然不可用。 */
interface SudoStore
{
    public function findPasswordHash(int $userId): ?string;

    /** 会话存在、属于本人、未吊销、未过期且 general sudo 窗口仍在未来才为真。 */
    public function isSudoActive(int $userId, int $sessionId, \DateTimeImmutable $now): bool;

    /** 仅在会话属于本人、未吊销且未过期时写窗口，返回是否写入。 */
    public function grantSudo(int $userId, int $sessionId, \DateTimeImmutable $until, \DateTimeImmutable $now, string $scope): bool;

    /** 会话存在、属于本人、未吊销、未过期且 mfa_rebind 短窗仍在未来才为真。 */
    public function isRebindActive(int $userId, int $sessionId, \DateTimeImmutable $now): bool;

    /** 账号维度记一次 sudo 验证尝试；实现必须跨 worker、跨实例共享计数。 */
    public function hitVerificationThrottle(int $userId, int $limit, int $windowSeconds): RateLimitDecision;
}
