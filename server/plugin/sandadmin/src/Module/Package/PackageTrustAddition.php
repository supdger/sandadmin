<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 部署方公钥加入本地白名单。顺序固定为锁定现有白名单、暂存候选、
 * 写审计、同目录 rename 生效；审计失败或候选损坏时绝不激活。
 * 文件 rename 与数据库插入无法做到真正跨系统原子，rename 失败时会留下
 * 一条审计记录但公钥未生效，本方法按失败如实返回。
 */
final class PackageTrustAddition
{
    public function __construct(
        private readonly string $whitelistFile,
        private readonly PackageTrustAudit $audit,
    ) {
    }

    /** @return array{added: bool, kid: ?string, fingerprint: ?string, problems: list<string>} */
    public function add(string $kid, string $pubkeyFile): array
    {
        if (!PackageTrustKey::validKid($kid) || PackageTrustKey::hasOfficialPrefix($kid)) {
            return $this->fail(PackageText::message('trust_kid_invalid'));
        }
        $text = is_file($pubkeyFile) ? file_get_contents($pubkeyFile) : false;
        if (!is_string($text)) {
            return $this->fail(PackageText::message('trust_pubkey_unreadable'));
        }
        $key = PackageTrustKey::fromText($kid, $text, PackageTrustKey::SOURCE_WHITELIST);
        if ($key === null) {
            return $this->fail(PackageText::message('trust_pubkey_unreadable'));
        }

        $dir = dirname($this->whitelistFile);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            return $this->fail(PackageText::message('trust_dir_failed'));
        }
        @chmod($dir, 0700);
        $lockFile = $dir . '/.whitelist.lock';
        $lockHandle = fopen($lockFile, 'c');
        if ($lockHandle === false) {
            return $this->fail(PackageText::message('trust_lock_failed'));
        }
        if (!flock($lockHandle, LOCK_EX)) {
            fclose($lockHandle);

            return $this->fail(PackageText::message('trust_lock_failed'));
        }

        try {
            @chmod($lockFile, 0600);
            $existing = PackageTrustFile::load($this->whitelistFile, PackageTrustKey::SOURCE_WHITELIST, true);
            if ($existing->problems() !== []) {
                return $this->fail(PackageText::message('trust_whitelist_invalid'));
            }
            $keys = $existing->keys();
            if (isset($keys[$kid])) {
                return $this->fail(PackageText::message('trust_key_duplicate'));
            }
            foreach ($keys as $existingKey) {
                if (hash_equals($existingKey->fingerprint, $key->fingerprint)) {
                    return $this->fail(PackageText::message('trust_key_duplicate'));
                }
            }
            $keys[$kid] = $key;
            $document = PackageTrustFile::encodeKeys($keys);
            $candidate = tempnam($dir, 'whitelist-');
            if ($candidate === false) {
                return $this->fail(PackageText::message('trust_candidate_failed'));
            }
            if (file_put_contents($candidate, $document) === false) {
                unlink($candidate);

                return $this->fail(PackageText::message('trust_candidate_failed'));
            }
            @chmod($candidate, 0600);
            try {
                $this->audit->recordAdd($key->kid, $key->fingerprint);
            } catch (\Throwable) {
                unlink($candidate);

                return $this->fail(PackageText::message('trust_audit_failed'));
            }
            if (!rename($candidate, $this->whitelistFile)) {
                unlink($candidate);

                return $this->fail(PackageText::message('trust_activate_failed'));
            }
            @chmod($this->whitelistFile, 0600);

            return [
                'added' => true,
                'kid' => $key->kid,
                'fingerprint' => $key->fingerprint,
                'problems' => [],
            ];
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /** @return array{added: false, kid: null, fingerprint: null, problems: list<string>} */
    private function fail(string $problem): array
    {
        return ['added' => false, 'kid' => null, 'fingerprint' => null, 'problems' => [$problem]];
    }
}
