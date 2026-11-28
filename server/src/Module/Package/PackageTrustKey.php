<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 受信验签公钥。publicKey 始终是 32 字节原始公钥，指纹只由原始公钥重算，
 * 不信任输入文件声称的指纹。
 */
final class PackageTrustKey
{
    public const SOURCE_OFFICIAL = 'official';
    public const SOURCE_TEST = 'test';
    public const SOURCE_WHITELIST = 'whitelist';

    private const KID_PATTERN = '/^[a-z0-9][a-z0-9._-]{1,63}$/';
    private const OFFICIAL_PREFIX = 'official-';
    private const TEST_PREFIX = 'official-test-';

    public readonly string $fingerprint;

    private function __construct(
        public readonly string $kid,
        public readonly string $publicKey,
        public readonly string $source,
    ) {
        $this->fingerprint = self::fingerprintFor($publicKey);
    }

    public static function validKid(string $kid): bool
    {
        return strlen($kid) <= 64 && preg_match(self::KID_PATTERN, $kid) === 1;
    }

    public static function isOfficialKid(string $kid): bool
    {
        return str_starts_with($kid, self::OFFICIAL_PREFIX) && !str_starts_with($kid, self::TEST_PREFIX);
    }

    public static function isTestKid(string $kid): bool
    {
        return str_starts_with($kid, self::TEST_PREFIX);
    }

    public static function hasOfficialPrefix(string $kid): bool
    {
        return str_starts_with($kid, self::OFFICIAL_PREFIX);
    }

    public static function fingerprintFor(string $publicKey): string
    {
        return hash('sha256', $publicKey);
    }

    public static function fromText(string $kid, string $text, string $source): ?self
    {
        $publicKey = self::decodeKey($text);
        if ($publicKey === null) {
            return null;
        }

        return self::fromRaw($kid, $publicKey, $source);
    }

    public static function fromRaw(string $kid, string $publicKey, string $source): ?self
    {
        if (!self::validKid($kid) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        if (!in_array($source, [self::SOURCE_OFFICIAL, self::SOURCE_TEST, self::SOURCE_WHITELIST], true)) {
            return null;
        }

        return new self($kid, $publicKey, $source);
    }

    /** 公钥文件接受原始 32 字节或 base64 文本；长度不符一律无效。 */
    public static function decodeKey(string $text): ?string
    {
        if (strlen($text) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $text;
        }
        $decoded = base64_decode(trim($text), true);

        return is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $decoded : null;
    }
}
