<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 信任根与白名单 JSON 文件解析。schema 严格闭合，坏 JSON、未知字段、
 * 重复 kid、重复公钥、错误密钥长度或指纹不一致都会产生 problem；
 * 调用方看到任一 problem 就必须拒绝验签。
 */
final class PackageTrustFile
{
    /**
     * @return array{keys: array<string, PackageTrustKey>, revoked_kids: array<string, true>, problems: list<string>}
     */
    public static function parse(string $content, string $source): array
    {
        $problems = [];
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return self::result([], [], ['invalid_json']);
        }
        $names = array_keys($decoded);
        sort($names);
        if ($names !== ['keys', 'revoked_kids', 'version']) {
            return self::result([], [], ['invalid_schema']);
        }
        if ($decoded['version'] !== 1 || !is_array($decoded['keys']) || !array_is_list($decoded['keys'])
            || !is_array($decoded['revoked_kids']) || !array_is_list($decoded['revoked_kids'])) {
            return self::result([], [], ['invalid_schema']);
        }

        $keys = [];
        $fingerprints = [];
        foreach ($decoded['keys'] as $entry) {
            $parsed = self::parseKey($entry, $source, $problems);
            if ($parsed === null) {
                continue;
            }
            if (isset($keys[$parsed->kid])) {
                $problems[] = 'duplicate_kid:' . $parsed->kid;
                continue;
            }
            if (isset($fingerprints[$parsed->fingerprint])) {
                $problems[] = 'duplicate_key:' . $parsed->kid;
                continue;
            }
            $keys[$parsed->kid] = $parsed;
            $fingerprints[$parsed->fingerprint] = true;
        }

        $revokedKids = [];
        foreach ($decoded['revoked_kids'] as $kid) {
            if (!is_string($kid) || !PackageTrustKey::validKid($kid)) {
                $problems[] = 'invalid_revoked_kid';
                continue;
            }
            if (isset($revokedKids[$kid])) {
                $problems[] = 'duplicate_revoked_kid:' . $kid;
                continue;
            }
            $revokedKids[$kid] = true;
        }
        if ($source === PackageTrustKey::SOURCE_WHITELIST && $revokedKids !== []) {
            $problems[] = 'whitelist_revoked_kids_not_allowed';
        }

        return self::result($keys, $revokedKids, array_values(array_unique($problems)));
    }

    public static function load(string $file, string $source, bool $missingAllowed): PackageTrustSet
    {
        if (!is_file($file)) {
            return $missingAllowed ? PackageTrustSet::empty() : PackageTrustSet::empty()->withProblem('trust_file_missing');
        }
        $content = file_get_contents($file);
        if (!is_string($content)) {
            return PackageTrustSet::empty()->withProblem('trust_file_unreadable');
        }
        $parsed = self::parse($content, $source);

        return new PackageTrustSet($parsed['keys'], $parsed['revoked_kids'], $parsed['problems']);
    }

    /**
     * 白名单序列化。 revoked_kids 固定为空：部署方本地文件不是吊销下发通道。
     *
     * @param array<string, PackageTrustKey> $keys
     */
    public static function encodeKeys(array $keys): string
    {
        ksort($keys);
        $entries = [];
        foreach ($keys as $key) {
            $entries[] = [
                'kid' => $key->kid,
                'alg' => 'Ed25519',
                'public_key' => base64_encode($key->publicKey),
                'fingerprint' => $key->fingerprint,
            ];
        }
        $encoded = json_encode([
            'version' => 1,
            'keys' => $entries,
            'revoked_kids' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('whitelist encode failed');
        }

        return $encoded . "\n";
    }

    /**
     * @param mixed $entry JSON 解码出的单个 key 对象
     * @param list<string> $problems
     */
    private static function parseKey(mixed $entry, string $source, array &$problems): ?PackageTrustKey
    {
        if (!is_array($entry) || array_is_list($entry)) {
            $problems[] = 'invalid_key_entry';

            return null;
        }
        $names = array_keys($entry);
        sort($names);
        if ($names !== ['alg', 'fingerprint', 'kid', 'public_key']) {
            $problems[] = 'invalid_key_schema';

            return null;
        }
        $kid = $entry['kid'];
        $publicKey = $entry['public_key'];
        $fingerprint = $entry['fingerprint'];
        if ($entry['alg'] !== 'Ed25519' || !is_string($kid) || !is_string($publicKey) || !is_string($fingerprint)) {
            $problems[] = 'invalid_key_value';

            return null;
        }
        if (!self::kidAllowed($kid, $source)) {
            $problems[] = 'invalid_kid_scope:' . $kid;

            return null;
        }
        $key = PackageTrustKey::fromText($kid, $publicKey, $source);
        if ($key === null) {
            $problems[] = 'invalid_public_key:' . $kid;

            return null;
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $fingerprint) || !hash_equals($key->fingerprint, $fingerprint)) {
            $problems[] = 'fingerprint_mismatch:' . $kid;

            return null;
        }

        return $key;
    }

    private static function kidAllowed(string $kid, string $source): bool
    {
        if (!PackageTrustKey::validKid($kid)) {
            return false;
        }

        return match ($source) {
            PackageTrustKey::SOURCE_OFFICIAL => PackageTrustKey::isOfficialKid($kid),
            PackageTrustKey::SOURCE_TEST => PackageTrustKey::isTestKid($kid),
            PackageTrustKey::SOURCE_WHITELIST => !PackageTrustKey::hasOfficialPrefix($kid),
            default => false,
        };
    }

    /**
     * @param array<string, PackageTrustKey> $keys
     * @param array<string, true> $revokedKids
     * @param list<string> $problems
     * @return array{keys: array<string, PackageTrustKey>, revoked_kids: array<string, true>, problems: list<string>}
     */
    private static function result(array $keys, array $revokedKids, array $problems): array
    {
        return ['keys' => $keys, 'revoked_kids' => $revokedKids, 'problems' => $problems];
    }
}
