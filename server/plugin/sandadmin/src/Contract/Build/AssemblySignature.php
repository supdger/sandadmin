<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/** 装配代次 Ed25519 签名与受信公钥根校验。 */
final class AssemblySignature
{
    /**
     * 返回写入清单 signature 字段的签名信封。
     * 私钥接受 64 字节 libsodium secret key 或其 base64 文本；也接受 32 字节 seed。
     *
     * @param array<string, mixed> $payload
     * @return array{alg: string, kid: string, sig: string}
     */
    public static function signPayload(array $payload, string $privateKey, string $kid): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $kid) !== 1) {
            throw new \RuntimeException('装配签名 key id 格式非法');
        }
        unset($payload['signature']);
        $secretKey = self::secretKey($privateKey);
        if ($secretKey === '') {
            throw new \RuntimeException('装配 Ed25519 私钥格式非法');
        }
        $signature = sodium_crypto_sign_detached(self::canonicalJson($payload), $secretKey);
        sodium_memzero($secretKey);

        return [
            'alg' => 'Ed25519',
            'kid' => $kid,
            'sig' => base64_encode($signature),
        ];
    }

    /**
     * 按受信公钥根验证清单 signature 字段；被吊销、未知或格式不符一律失败。
     *
     * @param array<string, mixed> $manifest
     */
    public static function verifyPayload(array $manifest, string $trustFile): void
    {
        $signature = $manifest['signature'] ?? null;
        if (!is_array($signature)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少代次签名');
        }
        $kid = $signature['kid'] ?? null;
        $encoded = $signature['sig'] ?? null;
        if (($signature['alg'] ?? null) !== 'Ed25519' || !is_string($kid) || $kid === '' || !is_string($encoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次签名格式非法');
        }
        $rawSignature = base64_decode($encoded, true);
        if (!is_string($rawSignature) || strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次签名长度非法');
        }

        $trust = self::readTrustRoot($trustFile);
        if (in_array($kid, $trust['revoked_kids'], true)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名公钥已被吊销');
        }
        $publicKey = $trust['keys'][$kid] ?? null;
        if ($publicKey === null || $publicKey === '') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名公钥不在受信根内');
        }

        $payload = $manifest;
        unset($payload['signature']);
        if (!sodium_crypto_sign_verify_detached($rawSignature, self::canonicalJson($payload), $publicKey)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次签名校验失败');
        }
    }

    /**
     * 与 N04 一致的规范化 JSON：对象键递归排序、无空白、UTF-8 原样输出。
     *
     * @param array<string, mixed> $payload
     */
    public static function canonicalJson(array $payload): string
    {
        $encoded = json_encode(self::normalize($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('装配签名载荷编码失败');
        }

        return $encoded;
    }

    /** @return array{keys: array<string, string>, revoked_kids: list<string>} */
    private static function readTrustRoot(string $trustFile): array
    {
        if (!is_file($trustFile)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 缺少装配签名受信根：' . $trustFile);
        }
        $raw = @file_get_contents($trustFile);
        if (!is_string($raw)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根不可读');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['version'] ?? null) !== 1) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根格式非法');
        }
        $rawKeys = $decoded['keys'] ?? null;
        $rawRevoked = $decoded['revoked_kids'] ?? [];
        if (!is_array($rawKeys) || !is_array($rawRevoked)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根字段非法');
        }

        $keys = [];
        foreach ($rawKeys as $entry) {
            if (!is_array($entry)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根公钥项非法');
            }
            $kid = $entry['kid'] ?? null;
            $public = $entry['public_key'] ?? null;
            $alg = $entry['alg'] ?? 'Ed25519';
            if (!is_string($kid) || $kid === '' || !is_string($public) || $alg !== 'Ed25519') {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根公钥字段非法');
            }
            $rawPublic = base64_decode($public, true);
            if (!is_string($rawPublic) || strlen($rawPublic) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根公钥长度非法');
            }
            if (isset($keys[$kid])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根 key id 重复');
            }
            $keys[$kid] = $rawPublic;
        }
        if ($keys === []) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名受信根没有可用公钥');
        }

        $revoked = [];
        foreach ($rawRevoked as $kid) {
            if (!is_string($kid) || $kid === '') {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配签名吊销项非法');
            }
            $revoked[] = $kid;
        }

        return ['keys' => $keys, 'revoked_kids' => array_values(array_unique($revoked))];
    }

    private static function secretKey(string $privateKey): string
    {
        $decoded = base64_decode($privateKey, true);
        $raw = is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ? $decoded : $privateKey;
        if (strlen($raw) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return $raw;
        }
        if (strlen($raw) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($raw));
        }
        throw new \RuntimeException('装配 Ed25519 私钥格式非法');
    }

    /** @return mixed */
    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn(mixed $item): mixed => self::normalize($item), $value);
        }
        ksort($value, SORT_STRING);
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = self::normalize($item);
        }

        return $normalized;
    }
}
