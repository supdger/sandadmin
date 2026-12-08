<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * RFC 6238 TOTP：SHA-1、6 位、30 秒步长。
 * 密钥明文只在绑定确认响应与内存瞬时出现；落库前必须由 Crypto 加密。
 */
final class Totp
{
    public const SECRET_BYTES = 20;
    public const PERIOD_SECONDS = 30;
    public const DIGITS = 6;
    public const ACCEPTED_STEPS = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function __construct()
    {
    }

    /** 160 位随机密钥，RFC 4648 Base32 无填充输出。 */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(self::SECRET_BYTES));
    }

    /** otpauth:// 手工/扫码绑定地址；label 内的冒号先剔除，避免解析歧义。 */
    public static function otpauthUrl(string $secret, string $issuer, string $account): string
    {
        self::assertSecret($secret);
        $issuer = str_replace(':', '', trim($issuer));
        $account = str_replace(':', '', trim($account));
        if ($issuer === '' || $account === '') {
            throw new \InvalidArgumentException('issuer 与 account 不能为空');
        }
        $label = rawurlencode($issuer . ':' . $account);
        $query = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD_SECONDS,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/' . $label . '?' . $query;
    }

    /** 指定 Unix 秒上的验证码。 */
    public static function codeAt(string $secret, int $timestamp): string
    {
        $key = self::base32Decode($secret);
        if ($key === null) {
            throw new \InvalidArgumentException('TOTP 密钥不是合法 Base32');
        }

        return self::codeForCounter($key, intdiv($timestamp, self::PERIOD_SECONDS));
    }

    /**
     * 在当前步与前后各 ACCEPTED_STEPS 步内匹配，返回命中的时间步。
     * 调用方必须把该时间步原子记入凭据；小于等于已用时间步即重放。
     */
    public static function matchingCounter(string $secret, string $code, int $timestamp): ?int
    {
        if (preg_match('/^\d{' . self::DIGITS . '}$/', $code) !== 1) {
            return null;
        }
        $key = self::base32Decode($secret);
        if ($key === null) {
            return null;
        }
        $counter = intdiv($timestamp, self::PERIOD_SECONDS);
        for ($offset = -self::ACCEPTED_STEPS; $offset <= self::ACCEPTED_STEPS; $offset++) {
            $candidate = $counter + $offset;
            if ($candidate < 0) {
                continue;
            }
            if (hash_equals(self::codeForCounter($key, $candidate), $code)) {
                return $candidate;
            }
        }

        return null;
    }

    /** 测试与恢复流程用：按时间步算验证码。 */
    public static function codeForCounter(string $binarySecret, int $counter): string
    {
        if ($counter < 0) {
            throw new \InvalidArgumentException('TOTP 时间步不能为负');
        }
        $binaryCounter = pack('NN', intdiv($counter, 0x100000000), $counter & 0xffffffff);
        $digest = hash_hmac('sha1', $binaryCounter, $binarySecret, true);
        $position = ord($digest[strlen($digest) - 1]) & 0x0f;
        $value = ((ord($digest[$position]) & 0x7f) << 24)
            | (ord($digest[$position + 1]) << 16)
            | (ord($digest[$position + 2]) << 8)
            | ord($digest[$position + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** @internal 只供密钥生成与测试读取。 */
    public static function base32Encode(string $binary): string
    {
        $encoded = '';
        $bitLength = 0;
        $buffer = 0;
        $length = strlen($binary);
        for ($index = 0; $index < $length; $index++) {
            $buffer = ($buffer << 8) | ord($binary[$index]);
            $bitLength += 8;
            while ($bitLength >= 5) {
                $bitLength -= 5;
                $encoded .= self::ALPHABET[($buffer >> $bitLength) & 0x1f];
            }
        }
        if ($bitLength > 0) {
            $encoded .= self::ALPHABET[($buffer << (5 - $bitLength)) & 0x1f];
        }

        return $encoded;
    }

    /** 宽容读取用户/配置里的 Base32：忽略空白与末尾填充，大小写不敏感。 */
    public static function base32Decode(string $encoded): ?string
    {
        $clean = strtoupper((string) preg_replace('/[\s=]+/', '', $encoded));
        if ($clean === '' || preg_match('/^[A-Z2-7]+$/', $clean) !== 1) {
            return null;
        }
        $binary = '';
        $bitLength = 0;
        $buffer = 0;
        $length = strlen($clean);
        for ($index = 0; $index < $length; $index++) {
            $value = strpos(self::ALPHABET, $clean[$index]);
            if ($value === false) {
                return null;
            }
            $buffer = ($buffer << 5) | $value;
            $bitLength += 5;
            if ($bitLength >= 8) {
                $bitLength -= 8;
                $binary .= chr(($buffer >> $bitLength) & 0xff);
            }
        }

        return $binary;
    }

    private static function assertSecret(string $secret): void
    {
        if (self::base32Decode($secret) === null) {
            throw new \InvalidArgumentException('TOTP 密钥不是合法 Base32');
        }
    }
}
