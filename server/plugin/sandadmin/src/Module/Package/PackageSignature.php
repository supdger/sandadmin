<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 离线包 Ed25519 分离签名验证。签名侧车必须是带 kid 的 JSON 信封，
 * 验签按 kid 从信任根与部署方白名单选钥；吊销、未知 kid、坏信封都拒绝。
 * 验签先于解包，坏输入返回 false 或问题清单，不向外抛异常。
 */
final class PackageSignature
{
    /**
     * 装/检包共用的验签步。verified 只在真实验签通过时为 true；
     * allowUnsigned 只豁免「完全未提供签名文件」，任何坏签名都不能被它放行。
     *
     * @return array{verified: bool, kid: ?string, source: ?string, problems: list<string>, error_code: ?string}
     */
    public static function checkPackage(
        string $zipFile,
        ?string $signatureFile,
        PackageTrustSet $trustedKeys,
        bool $allowUnsigned,
    ): array {
        if ($signatureFile === null) {
            if ($allowUnsigned) {
                return ['verified' => false, 'kid' => null, 'source' => null, 'problems' => [], 'error_code' => null];
            }

            return self::reject(PackageText::message('signature_missing'));
        }
        $content = self::readFile($signatureFile);
        if ($content === null) {
            return self::reject(PackageText::message('signature_unreadable'));
        }
        $envelope = self::decodeEnvelope($content);
        if ($envelope === null) {
            return self::reject(PackageText::message('signature_malformed'));
        }
        $kid = $envelope['kid'];
        if (!is_string($kid) || !PackageTrustKey::validKid($kid)) {
            return self::reject(PackageText::message('signature_kid_invalid'));
        }
        if ($envelope['alg'] !== 'Ed25519') {
            return self::reject(PackageText::message('signature_alg_invalid'));
        }
        $signature = is_string($envelope['sig']) ? self::decodeSignature($envelope['sig']) : null;
        if ($signature === null) {
            return self::reject(PackageText::message('signature_value_invalid'));
        }
        if ($trustedKeys->problems() !== []) {
            return self::reject(PackageText::message('trust_unavailable'));
        }
        if ($trustedKeys->isRevoked($kid)) {
            return self::reject(PackageText::message('signature_revoked_kid'));
        }
        $key = $trustedKeys->key($kid);
        if ($key === null) {
            return self::reject(PackageText::message('signature_unknown_kid'));
        }
        if (!self::verifyFile($zipFile, $signature, $key->publicKey)) {
            return self::reject(PackageText::message('signature_invalid'));
        }

        return [
            'verified' => true,
            'kid' => $key->kid,
            'source' => $key->source,
            'problems' => [],
            'error_code' => null,
        ];
    }

    /**
     * 先校验安装包 SHA-256 摘要，再执行 Ed25519 分离验签；任一失败均零副作用拒绝。
     *
     * @return array{verified: bool, sha256: ?string, kid: ?string, source: ?string, problems: list<string>, error_code: ?string}
     */
    public static function checkPackageWithDigest(
        string $zipFile,
        ?string $expectedSha256,
        ?string $signatureFile,
        PackageTrustSet $trustedKeys,
        bool $allowUnsigned,
    ): array {
        $computedSha = null;
        if ($expectedSha256 !== null) {
            $digest = PackageSupplyChain::verifyDigest($zipFile, $expectedSha256);
            if (!$digest['ok']) {
                return [
                    'verified' => false,
                    'sha256' => $digest['actual'],
                    'kid' => null,
                    'source' => null,
                    'problems' => $digest['problems'],
                    'error_code' => ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
                ];
            }
            $computedSha = $digest['actual'];
        } elseif (is_file($zipFile)) {
            $computed = hash_file('sha256', $zipFile);
            $computedSha = is_string($computed) ? $computed : null;
        }

        $sig = self::checkPackage($zipFile, $signatureFile, $trustedKeys, $allowUnsigned);

        return [
            'verified' => $sig['verified'],
            'sha256' => $computedSha,
            'kid' => $sig['kid'],
            'source' => $sig['source'],
            'problems' => $sig['problems'],
            'error_code' => $sig['error_code'],
        ];
    }

    /**
     * 对文件字节做 Ed25519 分离签名验证。签名与公钥接受原样字节或 base64
     * 文本，长度、编码、密钥任一不符都返回 false。
     */
    public static function verifyFile(string $file, string $signature, string $pubkey): bool
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if (!is_string($content)) {
            return false;
        }
        $rawSignature = self::decode($signature, SODIUM_CRYPTO_SIGN_BYTES);
        $rawKey = self::decode($pubkey, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        if ($rawSignature === null || $rawSignature === '' || $rawKey === null || $rawKey === '') {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($rawSignature, $content, $rawKey);
        } catch (\SodiumException) {
            return false;
        }
    }

    /** @return array{verified: false, kid: null, source: null, problems: list<string>, error_code: string} */
    private static function reject(string $problem): array
    {
        return [
            'verified' => false,
            'kid' => null,
            'source' => null,
            'problems' => [$problem],
            'error_code' => ErrorCodeRegistry::PLUGIN_SIGNATURE_INVALID,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function decodeEnvelope(string $content): ?array
    {
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        $names = array_keys($decoded);
        sort($names);
        if ($names !== ['alg', 'kid', 'sig']) {
            return null;
        }

        return ['alg' => $decoded['alg'], 'kid' => $decoded['kid'], 'sig' => $decoded['sig']];
    }

    private static function decodeSignature(string $value): ?string
    {
        if (strlen($value) % 4 !== 0 || preg_match('/^[A-Za-z0-9+\/]*={0,2}$/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode($value, true);

        return is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SIGN_BYTES ? $decoded : null;
    }

    /** 原样字节长度不符就按 base64 解一次；两种都对不上返回 null。 */
    private static function decode(string $value, int $length): ?string
    {
        if (strlen($value) === $length) {
            return $value;
        }
        $decoded = base64_decode(trim($value), true);

        return is_string($decoded) && strlen($decoded) === $length ? $decoded : null;
    }

    private static function readFile(string $file): ?string
    {
        $content = is_file($file) ? file_get_contents($file) : false;

        return is_string($content) ? $content : null;
    }
}
