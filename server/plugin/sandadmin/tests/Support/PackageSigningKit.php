<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

/**
 * development-only 测试签名钥夹具。种子只用于单元测试重放固定测试公钥的签名，
 * 不是生产私钥，不得复制进信任根、发布构建或任何生产配置。
 */
final class PackageSigningKit
{
    public const TEST_KID = 'official-test-hr1c-v1';

    private const TEST_SEED = '7df7116eb2e3feadcecc4a4d2ce3b28461a011c1c65aa529bb4332599c1084b5';

    public static function testPublicKey(): string
    {
        return sodium_crypto_sign_publickey(self::makeTestPair());
    }

    public static function signWithTestKey(string $bytes): string
    {
        return sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey(self::makeTestPair()));
    }

    /** 写严格 JSON 侧车信封；sig 入参是原始签名 bytes。 */
    public static function writeSidecar(string $file, string $kid, string $signature): void
    {
        $encoded = json_encode([
            'kid' => $kid,
            'alg' => 'Ed25519',
            'sig' => base64_encode($signature),
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || file_put_contents($file, $encoded) === false) {
            throw new \RuntimeException('无法写入测试签名侧车');
        }
    }

    /** @return non-empty-string */
    private static function makeTestPair(): string
    {
        $seed = sodium_hex2bin(self::TEST_SEED);
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new \RuntimeException('测试签名种子无效');
        }
        $pair = sodium_crypto_sign_seed_keypair($seed);
        if (strlen($pair) !== SODIUM_CRYPTO_SIGN_KEYPAIRBYTES) {
            throw new \RuntimeException('测试签名密钥对无效');
        }

        return $pair;
    }
}
