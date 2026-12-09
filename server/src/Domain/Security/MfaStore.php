<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 双因素持久化端口。所有核销方法都必须用数据库原子条件更新实现，
 * 先读后写在并发下不算兑现本接口。
 */
interface MfaStore
{
    public function findUser(int $userId): ?SecurityUser;

    /** 当前平台后台账号是否持有权限码；is_super 视为持有全部权限。 */
    public function userCan(int $userId, string $permission): bool;

    /** 操作人是否能代人重置目标 MFA；包含账号等级与角色数据范围判断。 */
    public function canResetMfa(int $operatorId, int $targetUserId): bool;

    public function findCredential(int $userId): ?MfaCredential;

    /** 保存待确认密钥；已有待确认凭据时替换并递增版本，已启用凭据不得被覆盖。 */
    public function savePendingSecret(int $userId, string $secretCiphertext): void;

    /** 受限重绑状态内替换已启用密钥；只有凭据版本仍匹配时才写入并递增版本。 */
    public function replaceActiveSecret(int $userId, string $secretCiphertext, int $credentialVersion, int $sessionId, \DateTimeImmutable $expireTime): bool;

    /**
     * 仅在仍未确认且时间步未用过时确认，并同事务写入首批恢复码摘要。
     *
     * @param list<string> $recoveryDigests 恢复码摘要；auditEvent 非空时同事务写审计
     */
    public function confirmCredential(int $userId, int $totpCounter, int $credentialVersion, array $recoveryDigests, ?SecurityAuditEvent $auditEvent = null, ?int $sessionId = null): bool;

    /** 仅在凭据已启用且时间步未用过时推进水位，返回是否抢到这次核销。 */
    public function consumeTotpCounter(int $userId, int $totpCounter, int $credentialVersion): bool;

    /** @param list<string> $digests 新摘要清单；旧未用摘要同事务作废；auditEvent 非空时同事务写审计 */
    public function replaceRecoveryCodes(int $userId, array $digests, ?SecurityAuditEvent $auditEvent = null): void;

    /** 原子把一张未用未作废恢复码标记为已用。 */
    public function consumeRecoveryCode(int $userId, string $digest): bool;

    public function countActiveRecoveryCodes(int $userId): int;

    /** 解绑/代人重置：删除当前凭据并作废全部未用恢复码。 */
    public function resetMfa(int $userId, ?SecurityAuditEvent $auditEvent = null): void;
}
