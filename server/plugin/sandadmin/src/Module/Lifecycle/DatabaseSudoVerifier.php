<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\Org\OrgSql;

/**
 * 基于 sand_system_user 的二次验证凭据校验器。
 * 每次核验同时复核账户启用态、is_super 与 authz_version，阻断撤权账号通过验证。
 */
final class DatabaseSudoVerifier implements SudoVerifier
{
    private const TOTP_PERIOD = 30;

    private const TOTP_DIGITS = 6;

    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private bool $cryptoResolved = false;

    private ?Crypto $crypto = null;

    public function __construct(
        private readonly Connection $connection,
        ?Crypto $crypto = null,
    ) {
        $this->crypto = $crypto;
        $this->cryptoResolved = $crypto !== null;
    }

    public function verify(int $userId, int $authzVersion, string $method, string $credential, \DateTimeImmutable $now): bool
    {
        if ($userId < 1 || $credential === '') {
            return false;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT password_hash, is_super, authz_version'
            . ' FROM sand_system_user'
            . ' WHERE id = :user_id AND status = 1 AND delete_time IS NULL'
            . ' LIMIT 1',
            ['user_id' => $userId],
        );
        if (!is_array($row)) {
            return false;
        }
        if (!self::truthy($row['is_super'] ?? null)) {
            return false;
        }
        if (OrgSql::int($row['authz_version'] ?? 0) !== $authzVersion) {
            return false;
        }
        if ($method === 'password') {
            $hash = $row['password_hash'] ?? null;

            return is_string($hash) && $hash !== '' && password_verify($credential, $hash);
        }
        $totp = $this->fetchTotpCredential($userId);
        if ($totp === null) {
            return false;
        }

        return $this->verifyAndConsumeTotp($totp['id'], $totp['secret'], $credential, $now);
    }

    public function availableMethods(int $userId): array
    {
        $methods = ['password'];
        if ($this->fetchTotpCredential($userId) !== null) {
            $methods[] = 'totp';
        }

        return $methods;
    }

    /** RFC 6238 TOTP 6 位码校验，容忍前后各 1 个 30 秒时间窗。 */
    public static function verifyTotp(string $base32Secret, string $code, \DateTimeImmutable $now): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return false;
        }
        $key = self::decodeBase32($base32Secret);
        if ($key === null || $key === '') {
            return false;
        }
        $counter = intdiv($now->getTimestamp(), self::TOTP_PERIOD);
        foreach ([-1, 0, 1] as $offset) {
            $expected = self::totpCode($key, $counter + $offset);
            if (hash_equals($expected, $code)) {
                return true;
            }
        }

        return false;
    }

    public static function totpCode(string $rawKey, int $counter): string
    {
        $binary = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $digest = hash_hmac('sha1', $binary, $rawKey, true);
        $offset = ord($digest[19]) & 0x0F;
        $value = ((ord($digest[$offset]) & 0x7F) << 24)
            | ((ord($digest[$offset + 1]) & 0xFF) << 16)
            | ((ord($digest[$offset + 2]) & 0xFF) << 8)
            | (ord($digest[$offset + 3]) & 0xFF);
        $mod = 10 ** self::TOTP_DIGITS;

        return str_pad((string) ($value % $mod), self::TOTP_DIGITS, '0', STR_PAD_LEFT);
    }

    /** @return array{id: int, secret: string}|null */
    private function fetchTotpCredential(int $userId): ?array
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT id, secret_ciphertext FROM sand_system_mfa_credential'
                . " WHERE user_id = :user_id AND method = 'totp' AND status = 1 LIMIT 1",
                ['user_id' => $userId],
            );
            if (!is_array($row) || !is_numeric($row['id'] ?? null) || !is_string($row['secret_ciphertext'] ?? null)) {
                return null;
            }
            $crypto = $this->resolveCrypto();
            if ($crypto === null) {
                return null;
            }
            $secret = $crypto->decrypt($row['secret_ciphertext']);

            return ['id' => (int) $row['id'], 'secret' => $secret];
        } catch (\Throwable) {
            // MFA 权威存储或解密失败时 fail-closed：只表示 TOTP 不可用，绝不回退明文 setting。
            return null;
        }
    }

    private function verifyAndConsumeTotp(int $credentialId, string $base32Secret, string $code, \DateTimeImmutable $now): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return false;
        }
        $key = self::decodeBase32($base32Secret);
        if ($key === null || $key === '') {
            return false;
        }
        $counter = intdiv($now->getTimestamp(), self::TOTP_PERIOD);
        $matched = null;
        foreach ([-1, 0, 1] as $offset) {
            $candidate = $counter + $offset;
            if ($candidate >= 0 && hash_equals(self::totpCode($key, $candidate), $code)) {
                $matched = $candidate;
                break;
            }
        }
        if ($matched === null) {
            return false;
        }

        try {
            // RFC 6238 §5.2：同一时间步只允许接受一次；唯一键在并发下原子裁决。
            $this->connection->executeStatement(
                'INSERT INTO sand_system_mfa_totp_step (credential_id, time_step, request_hash)'
                . ' VALUES (:credential_id, :time_step, NULL)',
                ['credential_id' => $credentialId, 'time_step' => $matched],
            );
            $this->connection->executeStatement(
                'DELETE FROM sand_system_mfa_totp_step WHERE credential_id = :credential_id AND time_step < :floor',
                ['credential_id' => $credentialId, 'floor' => $matched - 2],
            );

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveCrypto(): ?Crypto
    {
        if ($this->cryptoResolved) {
            return $this->crypto;
        }
        $this->cryptoResolved = true;
        try {
            $this->crypto = new Crypto(EnvKeyProvider::fromEnv());
        } catch (\Throwable) {
            $this->crypto = null;
        }

        return $this->crypto;
    }

    private static function decodeBase32(string $input): ?string
    {
        $clean = strtoupper(rtrim(preg_replace('/\s+/', '', $input) ?? '', '='));
        if ($clean === '') {
            return null;
        }
        $buffer = 0;
        $bits = 0;
        $output = '';
        $length = strlen($clean);
        for ($index = 0; $index < $length; $index++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$index]);
            if ($pos === false) {
                return null;
            }
            $buffer = ($buffer << 5) | $pos;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $output .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        return $output;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
