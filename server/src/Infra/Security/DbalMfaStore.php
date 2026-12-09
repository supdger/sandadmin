<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Security\MfaCredential;
use Sandadmin\Domain\Security\SecurityAuditEvent;
use Sandadmin\Domain\Security\MfaStore;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * sand_system_mfa_credential / sand_system_mfa_recovery_code 的进程安全 DBAL 实现。
 * 这两张表与角色 must_enroll_mfa 字段来自独立候选迁移；本类不做 DDL。
 * 每次操作经 ProcessDatabase 取当前连接，断线重建后不会按住旧 PDO 不放。
 */
final class DbalMfaStore implements MfaStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(private readonly ProcessDatabase $database)
    {
    }

    public function findUser(int $userId): ?SecurityUser
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT u.id, COALESCE(u.username, u.phone) AS account_name,'
            . ' (u.is_super OR EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role aur'
            . ' JOIN sand_system_role ar ON ar.id = aur.role_id AND ar.status = 1'
            . ' JOIN sand_system_role_permission arp ON arp.role_id = ar.id'
            . ' WHERE aur.user_id = u.id AND arp.permission_code IN (:admin_codes)'
            . ' )) AS effective_admin,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = u.id AND r.status = 1 AND r.must_enroll_mfa'
            . ' ) AS role_requires_mfa'
            . ' FROM sand_system_user u WHERE u.id = :id AND u.status = 1 AND u.delete_time IS NULL',
            ['id' => $userId, 'admin_codes' => PermissionRegistry::ADMIN_CODES],
            ['admin_codes' => ArrayParameterType::STRING],
        );
        if (!is_array($row)) {
            return null;
        }

        $id = $row['id'] ?? null;
        $accountName = $row['account_name'] ?? null;
        if (!is_numeric($id) || !is_string($accountName)) {
            throw new \RuntimeException('账号安全快照损坏');
        }

        return new SecurityUser(
            (int) $id,
            $accountName,
            $this->booleanValue($row['effective_admin'] ?? null),
            $this->booleanValue($row['role_requires_mfa'] ?? null),
        );
    }


    public function userCan(int $userId, string $permission): bool
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT u.is_super,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' JOIN sand_system_role_permission rp ON rp.role_id = r.id'
            . ' WHERE ur.user_id = u.id AND rp.permission_code = :permission'
            . ' ) AS has_permission'
            . ' FROM sand_system_user u WHERE u.id = :id AND u.status = 1 AND u.delete_time IS NULL',
            ['id' => $userId, 'permission' => $permission],
        );
        if (!is_array($row)) {
            return false;
        }

        return $this->booleanValue($row['is_super'] ?? null) || $this->booleanValue($row['has_permission'] ?? null);
    }

    public function canResetMfa(int $operatorId, int $targetUserId): bool
    {
        if ($operatorId === $targetUserId) {
            return false;
        }
        $operator = $this->dbal()->fetchAssociative(
            'SELECT is_super, dept_id FROM sand_system_user WHERE id = :id AND status = 1 AND delete_time IS NULL',
            ['id' => $operatorId],
        );
        $target = $this->dbal()->fetchAssociative(
            'SELECT is_super, is_admin, dept_id FROM sand_system_user WHERE id = :id AND status = 1 AND delete_time IS NULL',
            ['id' => $targetUserId],
        );
        if (!is_array($operator) || !is_array($target)) {
            return false;
        }
        if ($this->booleanValue($operator['is_super'] ?? null)) {
            return true;
        }
        // 非超级管理员不能卸掉高等级账号的第二道锁，即使他持有重置权限码。
        if ($this->booleanValue($target['is_super'] ?? null) || $this->booleanValue($target['is_admin'] ?? null)) {
            return false;
        }
        $scopes = $this->dbal()->fetchFirstColumn(
            'SELECT DISTINCT r.data_scope FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = :id AND r.status = 1',
            ['id' => $operatorId],
        );
        $operatorDept = is_numeric($operator['dept_id'] ?? null) ? (int) $operator['dept_id'] : null;
        $targetDept = is_numeric($target['dept_id'] ?? null) ? (int) $target['dept_id'] : null;
        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                continue;
            }
            if ($scope === 'all') {
                return true;
            }
            if ($scope === 'dept' && $operatorDept !== null && $operatorDept === $targetDept) {
                return true;
            }
            if ($scope === 'dept_and_child' && $operatorDept !== null && $this->deptWithin($targetDept, $operatorDept)) {
                return true;
            }
            if ($scope === 'custom' && $targetDept !== null && $this->customScopeContains($operatorId, $targetDept)) {
                return true;
            }
        }

        return false;
    }

    public function findCredential(int $userId): ?MfaCredential
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT user_id, secret_ciphertext, confirmed_time, last_totp_counter, credential_version,'
            . ' pending_secret_ciphertext, pending_session_id, pending_expire_time'
            . ' FROM sand_system_mfa_credential WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
        if (!is_array($row)) {
            return null;
        }

        $credentialUserId = $row['user_id'] ?? null;
        $ciphertext = $row['secret_ciphertext'] ?? null;
        $lastCounter = $row['last_totp_counter'] ?? null;
        if (!is_numeric($credentialUserId) || !is_string($ciphertext)) {
            throw new \RuntimeException('双因素凭据数据损坏');
        }

        return new MfaCredential(
            (int) $credentialUserId,
            $ciphertext,
            $this->timeValue($row['confirmed_time'] ?? null),
            is_numeric($lastCounter) ? (int) $lastCounter : null,
            is_numeric($row['credential_version'] ?? null) ? (int) $row['credential_version'] : 1,
            is_string($row['pending_secret_ciphertext'] ?? null) ? $row['pending_secret_ciphertext'] : null,
            is_numeric($row['pending_session_id'] ?? null) ? (int) $row['pending_session_id'] : null,
            $this->timeValue($row['pending_expire_time'] ?? null),
        );
    }

    public function savePendingSecret(int $userId, string $secretCiphertext): void
    {
        $existing = $this->findCredential($userId);
        if ($existing !== null && $existing->isActive()) {
            throw new \RuntimeException('已启用双因素凭据不允许覆盖');
        }
        if ($existing !== null) {
            $changed = $this->dbal()->executeStatement(
                'UPDATE sand_system_mfa_credential'
                . ' SET secret_ciphertext = :secret, confirmed_time = NULL, last_totp_counter = NULL, credential_version = credential_version + 1, update_time = :now'
                . ' WHERE user_id = :user_id AND confirmed_time IS NULL',
                [
                    'secret' => $secretCiphertext,
                    'now' => $this->nowSql(),
                    'user_id' => $userId,
                ],
            );
            if ($changed < 1) {
                throw new \RuntimeException('待绑定双因素凭据保存失败');
            }

            return;
        }
        $this->dbal()->executeStatement(
            'INSERT INTO sand_system_mfa_credential (user_id, secret_ciphertext)'
            . ' VALUES (:user_id, :secret)',
            ['user_id' => $userId, 'secret' => $secretCiphertext],
        );
    }

    public function replaceActiveSecret(int $userId, string $secretCiphertext, int $credentialVersion, int $sessionId, \DateTimeImmutable $expireTime): bool
    {
        return $this->dbal()->executeStatement(
            'UPDATE sand_system_mfa_credential'
            . ' SET pending_secret_ciphertext = :secret, pending_session_id = :session, pending_expire_time = :expire,'
            . ' credential_version = credential_version + 1, update_time = :now'
            . ' WHERE user_id = :user_id AND credential_version = :version AND confirmed_time IS NOT NULL',
            [
                'secret' => $secretCiphertext,
                'session' => $sessionId,
                'expire' => $this->dialect()->formatTime($expireTime),
                'now' => $this->nowSql(),
                'user_id' => $userId,
                'version' => $credentialVersion,
            ],
        ) === 1;
    }

    public function confirmCredential(int $userId, int $totpCounter, int $credentialVersion, array $recoveryDigests, ?SecurityAuditEvent $auditEvent = null, ?int $sessionId = null): bool
    {
        $now = $this->nowSql();
        $connection = $this->dbal();
        $connection->beginTransaction();
        try {
            $params = [
                'confirmed_time' => $now,
                'counter' => $totpCounter,
                'update_time' => $now,
                'user_id' => $userId,
                'counter_floor' => $totpCounter,
                'version' => $credentialVersion,
                'session' => $sessionId ?? 0,
            ];
            $changed = $connection->executeStatement(
                'UPDATE sand_system_mfa_credential'
                . ' SET confirmed_time = :confirmed_time, last_totp_counter = :counter, update_time = :update_time'
                . ' WHERE user_id = :user_id AND credential_version = :version AND confirmed_time IS NULL'
                . ' AND (last_totp_counter IS NULL OR last_totp_counter < :counter_floor)',
                $params,
            );
            if ($changed < 1) {
                // 重绑确认在同一 UPDATE 内复核候选密钥、发起会话、短窗与版本，
                // 成功后原子把候选密钥换入主密钥；旧因子在确认前始终可用。
                $changed = $connection->executeStatement(
                    'UPDATE sand_system_mfa_credential'
                    . ' SET secret_ciphertext = pending_secret_ciphertext, confirmed_time = :confirmed_time,'
                    . ' last_totp_counter = :counter, credential_version = credential_version + 1,'
                    . ' pending_secret_ciphertext = NULL, pending_session_id = NULL, pending_expire_time = NULL, update_time = :update_time'
                    . ' WHERE user_id = :user_id AND credential_version = :version AND confirmed_time IS NOT NULL'
                    . ' AND pending_secret_ciphertext IS NOT NULL AND pending_session_id = :session'
                    . ' AND pending_expire_time > :confirmed_time'
                    . ' AND (last_totp_counter IS NULL OR last_totp_counter < :counter_floor)',
                    $params,
                );
            }
            if ($changed < 1) {
                $connection->rollBack();

                return false;
            }
            $this->replaceDigestsInsideTransaction($connection, $userId, $recoveryDigests, $now);
            $connection->executeStatement(
                'UPDATE sand_system_session SET sudo_until_time = NULL, sudo_scope = NULL'
                . " WHERE user_id = :user_id AND id = :session_id AND sudo_scope = 'mfa_rebind'",
                ['user_id' => $userId, 'session_id' => $sessionId ?? 0],
            );
            $connection->executeStatement(
                "UPDATE sand_system_session SET access_scope = 'general'"
                . " WHERE user_id = :user_id AND id = :session_id AND access_scope = 'mfa_enroll' AND revoked_time IS NULL",
                ['user_id' => $userId, 'session_id' => $sessionId ?? 0],
            );
            if ($auditEvent !== null) {
                $this->insertAuditEvent($connection, $auditEvent);
            }
            $connection->commit();

            return true;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw new \RuntimeException('双因素绑定确认失败', 0, $error);
        }
    }

    public function consumeTotpCounter(int $userId, int $totpCounter, int $credentialVersion): bool
    {
        return $this->dbal()->executeStatement(
            'UPDATE sand_system_mfa_credential'
            . ' SET last_totp_counter = :counter, update_time = :update_time'
            . ' WHERE user_id = :user_id AND credential_version = :version AND confirmed_time IS NOT NULL'
            . ' AND (last_totp_counter IS NULL OR last_totp_counter < :counter_floor)',
            [
                'counter' => $totpCounter,
                'update_time' => $this->nowSql(),
                'user_id' => $userId,
                'counter_floor' => $totpCounter,
                'version' => $credentialVersion,
            ],
        ) > 0;
    }

    public function replaceRecoveryCodes(int $userId, array $digests, ?SecurityAuditEvent $auditEvent = null): void
    {
        $now = $this->nowSql();
        $connection = $this->dbal();
        $connection->beginTransaction();
        try {
            $this->lockActiveCredential($connection, $userId);
            $this->replaceDigestsInsideTransaction($connection, $userId, $digests, $now);
            if ($auditEvent !== null) {
                $this->insertAuditEvent($connection, $auditEvent);
            }
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($error instanceof \RuntimeException) {
                throw $error;
            }
            throw new \RuntimeException('恢复码重置失败', 0, $error);
        }
    }

    public function consumeRecoveryCode(int $userId, string $digest): bool
    {
        return $this->dbal()->executeStatement(
            'UPDATE sand_system_mfa_recovery_code'
            . ' SET used_time = :used_time'
            . ' WHERE user_id = :user_id AND code_hash = :digest'
            . ' AND used_time IS NULL AND revoked_time IS NULL',
            [
                'used_time' => $this->nowSql(),
                'user_id' => $userId,
                'digest' => $digest,
            ],
        ) > 0;
    }

    public function countActiveRecoveryCodes(int $userId): int
    {
        $count = $this->dbal()->fetchOne(
            'SELECT COUNT(*) FROM sand_system_mfa_recovery_code'
            . ' WHERE user_id = :user_id AND used_time IS NULL AND revoked_time IS NULL',
            ['user_id' => $userId],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    public function resetMfa(int $userId, ?SecurityAuditEvent $auditEvent = null): void
    {
        $now = $this->nowSql();
        $connection = $this->dbal();
        $connection->beginTransaction();
        try {
            $connection->executeStatement(
                'DELETE FROM sand_system_mfa_credential WHERE user_id = :user_id',
                ['user_id' => $userId],
            );
            $connection->executeStatement(
                'UPDATE sand_system_mfa_recovery_code SET revoked_time = :now'
                . ' WHERE user_id = :user_id AND used_time IS NULL AND revoked_time IS NULL',
                ['now' => $now, 'user_id' => $userId],
            );
            $connection->executeStatement(
                'UPDATE sand_system_session SET sudo_until_time = NULL, sudo_scope = NULL,'
                . " revoked_time = CURRENT_TIMESTAMP, revoked_reason = 'mfa_reset'"
                . ' WHERE user_id = :user_id AND revoked_time IS NULL',
                ['user_id' => $userId],
            );
            if ($auditEvent !== null) {
                $this->insertAuditEvent($connection, $auditEvent);
            }
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw new \RuntimeException('双因素重置失败', 0, $error);
        }
    }

    /** 审计行与本次安全变更共用事务；审计写不进时整个变更一起回滚。 */
    private function insertAuditEvent(Connection $connection, SecurityAuditEvent $event): void
    {
        $connection->insert('sand_system_audit_log', [
            'actor_type' => 'user',
            'actor_id' => $event->actorId,
            'actor_name' => mb_substr($event->actorName, 0, 20),
            'module' => 'security',
            'action' => mb_substr($event->action, 0, 96),
            'action_text' => mb_substr($event->actionText, 0, 255),
            'target_type' => 'user',
            'target_id' => (string) $event->targetUserId,
            'target_label' => mb_substr($event->targetLabel, 0, 128),
            'succeeded' => true,
            'changes' => null,
            'ip' => self::validIp($event->ip),
            'location' => '',
            'device_label' => $event->deviceLabel === null ? '' : mb_substr($event->deviceLabel, 0, 64),
            'request_id' => mb_substr($event->requestId, 0, 64),
        ], [
            'succeeded' => Types::BOOLEAN,
        ]);
    }

    private static function validIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP) === false ? null : $ip;
    }

    /** @param list<string> $digests */
    private function replaceDigestsInsideTransaction(Connection $connection, int $userId, array $digests, string $now): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_mfa_recovery_code SET revoked_time = :now'
            . ' WHERE user_id = :user_id AND used_time IS NULL AND revoked_time IS NULL',
            ['now' => $now, 'user_id' => $userId],
        );
        foreach ($digests as $digest) {
            $connection->executeStatement(
                'INSERT INTO sand_system_mfa_recovery_code (user_id, code_hash) VALUES (:user_id, :digest)',
                ['user_id' => $userId, 'digest' => $digest],
            );
        }
    }

    /** 恢复码重置先锁凭据行，避免与解绑/代人重置并发时出现已解锁新码。 */
    private function lockActiveCredential(Connection $connection, int $userId): void
    {
        $confirmedTime = $connection->fetchOne(
            'SELECT confirmed_time FROM sand_system_mfa_credential WHERE user_id = :user_id FOR UPDATE',
            ['user_id' => $userId],
        );
        if (!is_string($confirmedTime) || trim($confirmedTime) === '') {
            throw new \RuntimeException('双因素还没有开启');
        }
    }

    private function deptWithin(?int $deptId, int $ancestorId): bool
    {
        $current = $deptId;
        for ($depth = 0; $current !== null && $depth < 32; $depth++) {
            if ($current === $ancestorId) {
                return true;
            }
            $parent = $this->dbal()->fetchOne(
                'SELECT parent_id FROM sand_system_dept WHERE id = :id',
                ['id' => $current],
            );
            $current = is_numeric($parent) ? (int) $parent : null;
        }

        return false;
    }

    private function customScopeContains(int $operatorId, int $targetDeptId): bool
    {
        $found = $this->dbal()->fetchOne(
            'SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' JOIN sand_system_role_dept rd ON rd.role_id = r.id'
            . " WHERE ur.user_id = :user AND r.data_scope = 'custom' AND rd.dept_id = :dept"
            . ' LIMIT 1',
            ['user' => $operatorId, 'dept' => $targetDeptId],
        );

        return $found !== false && $found !== null;
    }

    private function dbal(): Connection
    {
        return $this->database->dbal();
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->dbal());
    }

    private function nowSql(): string
    {
        return $this->dialect()->formatTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    private function timeValue(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('Y-m-d H:i:sP', $value)
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));

        return $time instanceof \DateTimeImmutable ? $time->setTimezone(new \DateTimeZone('UTC')) : null;
    }

    private function booleanValue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
