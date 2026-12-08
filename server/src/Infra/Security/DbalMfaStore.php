<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Security\MfaCredential;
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
            'SELECT u.id, COALESCE(u.username, u.phone) AS account_name, u.is_admin,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = u.id AND r.status = 1 AND r.must_enroll_mfa'
            . ' ) AS role_requires_mfa'
            . ' FROM sand_system_user u WHERE u.id = :id AND u.status = 1 AND u.delete_time IS NULL',
            ['id' => $userId],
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
            $this->booleanValue($row['is_admin'] ?? null),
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

    public function findCredential(int $userId): ?MfaCredential
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT user_id, secret_ciphertext, confirmed_time, last_totp_counter'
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
                . ' SET secret_ciphertext = :secret, confirmed_time = NULL, last_totp_counter = NULL, update_time = :now'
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

    public function confirmCredential(int $userId, int $totpCounter, array $recoveryDigests): bool
    {
        $now = $this->nowSql();
        $connection = $this->dbal();
        $connection->beginTransaction();
        try {
            $changed = $connection->executeStatement(
                'UPDATE sand_system_mfa_credential'
                . ' SET confirmed_time = :confirmed_time, last_totp_counter = :counter, update_time = :update_time'
                . ' WHERE user_id = :user_id AND confirmed_time IS NULL'
                . ' AND (last_totp_counter IS NULL OR last_totp_counter < :counter_floor)',
                [
                    'confirmed_time' => $now,
                    'counter' => $totpCounter,
                    'update_time' => $now,
                    'user_id' => $userId,
                    'counter_floor' => $totpCounter,
                ],
            );
            if ($changed < 1) {
                $connection->rollBack();

                return false;
            }
            $this->replaceDigestsInsideTransaction($connection, $userId, $recoveryDigests, $now);
            $connection->commit();

            return true;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw new \RuntimeException('双因素绑定确认失败', 0, $error);
        }
    }

    public function consumeTotpCounter(int $userId, int $totpCounter): bool
    {
        return $this->dbal()->executeStatement(
            'UPDATE sand_system_mfa_credential'
            . ' SET last_totp_counter = :counter, update_time = :update_time'
            . ' WHERE user_id = :user_id AND confirmed_time IS NOT NULL'
            . ' AND (last_totp_counter IS NULL OR last_totp_counter < :counter_floor)',
            [
                'counter' => $totpCounter,
                'update_time' => $this->nowSql(),
                'user_id' => $userId,
                'counter_floor' => $totpCounter,
            ],
        ) > 0;
    }

    public function replaceRecoveryCodes(int $userId, array $digests): void
    {
        $now = $this->nowSql();
        $connection = $this->dbal();
        $connection->beginTransaction();
        try {
            $this->lockActiveCredential($connection, $userId);
            $this->replaceDigestsInsideTransaction($connection, $userId, $digests, $now);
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

    public function resetMfa(int $userId): void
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
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw new \RuntimeException('双因素重置失败', 0, $error);
        }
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
