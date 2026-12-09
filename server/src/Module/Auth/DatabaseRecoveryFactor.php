<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Security\RecoveryCode;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgSql;

/**
 * 找回密码的账号级第二因子门禁。MFA 结构未安装的过渡环境不要求普通账号；
 * 结构就绪后，已绑定账号必须核销真实 TOTP 或恢复码，强制绑定但未绑定的账号
 * 不能自助绕过，只能走管理员代人重置这一受控人工恢复通道。
 */
final readonly class DatabaseRecoveryFactor implements RecoverySecondFactor
{
    public function __construct(
        private Connection $connection,
        private ?Crypto $crypto,
    ) {
    }

    /** @param array<string, mixed> $proof */
    public function assertEligible(int $userId, array $proof): void
    {
        if (!$this->mfaSchemaReady()) {
            // 表结构或策略读取不可判定时不能按“无需第二因子”放行改密。
            throw AuthException::recoveryUnavailable();
        }
        $user = $this->securityUser($userId);
        if ($user === null) {
            throw AuthException::invalidToken();
        }
        $credential = $this->connection->fetchAssociative(
            'SELECT secret_ciphertext, last_totp_counter FROM sand_system_mfa_credential'
            . ' WHERE user_id = :user AND confirmed_time IS NOT NULL',
            ['user' => $userId],
        );
        if ($credential === false) {
            if ($user['required']) {
                throw AuthException::invalid(['second_factor' => [ErrorText::detail('recovery_self_service_forbidden')]]);
            }

            return;
        }

        $code = $proof['code'] ?? $proof['totp'] ?? $proof['recovery_code'] ?? null;
        if (!is_string($code) || trim($code) === '') {
            throw AuthException::invalid(['second_factor' => [ErrorText::detail('second_factor_required')]]);
        }
        if ($this->consumeTotp($userId, $credential, $code) || $this->consumeRecoveryCode($userId, $code)) {
            return;
        }

        throw AuthException::invalid(['second_factor' => [ErrorText::detail('second_factor_invalid')]]);
    }

    /** @return array{required: bool}|null */
    private function securityUser(int $userId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.is_super,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role aur'
            . ' JOIN sand_system_role ar ON ar.id = aur.role_id AND ar.status = 1'
            . ' JOIN sand_system_role_permission arp ON arp.role_id = ar.id'
            . ' WHERE aur.user_id = u.id AND arp.permission_code IN (:admin_codes)'
            . ' ) AS effective_admin,'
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

        return [
            'required' => $this->truthy($row['effective_admin'] ?? null)
                || $this->truthy($row['is_super'] ?? null)
                || $this->truthy($row['role_requires_mfa'] ?? null),
        ];
    }

    /** @param array<string, mixed> $credential */
    private function consumeTotp(int $userId, array $credential, string $code): bool
    {
        if ($this->crypto === null || preg_match('/^[0-9]{6}$/', $code) !== 1) {
            return false;
        }
        $ciphertext = $credential['secret_ciphertext'] ?? null;
        if (!is_string($ciphertext)) {
            return false;
        }
        $counter = Totp::matchingCounter($this->crypto->decrypt($ciphertext), $code, time());
        if ($counter === null) {
            return false;
        }

        return $this->connection->executeStatement(
            'UPDATE sand_system_mfa_credential SET last_totp_counter = :counter, update_time = CURRENT_TIMESTAMP'
            . ' WHERE user_id = :user AND confirmed_time IS NOT NULL'
            . ' AND (last_totp_counter IS NULL OR last_totp_counter < :counter_floor)',
            ['counter' => $counter, 'counter_floor' => $counter, 'user' => $userId],
        ) === 1;
    }

    private function consumeRecoveryCode(int $userId, string $code): bool
    {
        $digest = RecoveryCode::digest($code);
        if ($digest === null) {
            return false;
        }

        return $this->connection->executeStatement(
            'UPDATE sand_system_mfa_recovery_code SET used_time = CURRENT_TIMESTAMP'
            . ' WHERE user_id = :user AND code_hash = :digest AND used_time IS NULL AND revoked_time IS NULL',
            ['user' => $userId, 'digest' => $digest],
        ) === 1;
    }

    private function mfaSchemaReady(): bool
    {
        $dialect = SqlDialect::fromConnection($this->connection);
        if ($dialect->isMysql()) {
            $count = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name IN (\'sand_system_mfa_credential\', \'sand_system_mfa_recovery_code\')',
            );
        } else {
            $count = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = current_schema() AND table_name IN (\'sand_system_mfa_credential\', \'sand_system_mfa_recovery_code\')',
            );
        }

        return OrgSql::int($count) === 2;
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
