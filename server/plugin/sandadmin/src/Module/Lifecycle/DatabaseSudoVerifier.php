<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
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

    public function __construct(private readonly Connection $connection)
    {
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
        $secret = $this->fetchTotpSecret($userId);
        if ($secret === null) {
            return false;
        }

        return self::verifyTotp($secret, $credential, $now);
    }

    public function availableMethods(int $userId): array
    {
        $methods = ['password'];
        if ($this->fetchTotpSecret($userId) !== null) {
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

    private function fetchTotpSecret(int $userId): ?string
    {
        try {
            $stored = $this->connection->fetchOne(
                'SELECT value FROM sand_system_setting WHERE '
                . (str_contains(strtolower($this->connection->getDriver()::class), 'mysql') ? '`key`' : '"key"')
                . ' = :setting_key LIMIT 1',
                ['setting_key' => 'security.totp.secret.' . $userId],
            );
            if (!is_string($stored) || $stored === '') {
                return null;
            }
            $decoded = json_decode($stored, true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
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
