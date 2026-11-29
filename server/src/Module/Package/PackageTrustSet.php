<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 一次验签使用的受信公钥集合。problems 非空表示信任配置已损坏，
 * 调用方必须 fail-closed；吊销表优先于同名受信公钥。
 */
final class PackageTrustSet
{
    /**
     * @param array<string, PackageTrustKey> $keys
     * @param array<string, true> $revokedKids
     * @param list<string> $problems
     */
    public function __construct(
        private readonly array $keys = [],
        private readonly array $revokedKids = [],
        private readonly array $problems = [],
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    public function key(string $kid): ?PackageTrustKey
    {
        if ($this->isRevoked($kid)) {
            return null;
        }

        return $this->keys[$kid] ?? null;
    }

    public function isRevoked(string $kid): bool
    {
        return isset($this->revokedKids[$kid]);
    }

    /** @return array<string, PackageTrustKey> */
    public function keys(): array
    {
        return $this->keys;
    }

    /** @return array<string, true> */
    public function revokedKids(): array
    {
        return $this->revokedKids;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** 合并两组受信配置；重复 kid 或重复公钥都使整个集合 fail-closed。 */
    public function merge(self $other): self
    {
        $problems = array_merge($this->problems, $other->problems);
        $keys = $this->keys;
        foreach ($other->keys as $kid => $key) {
            if (isset($keys[$kid])) {
                $problems[] = 'duplicate_kid:' . $kid;
                continue;
            }
            foreach ($keys as $existing) {
                if (hash_equals($existing->fingerprint, $key->fingerprint)) {
                    $problems[] = 'duplicate_key:' . $kid;
                    continue 2;
                }
            }
            $keys[$kid] = $key;
        }

        return new self($keys, $this->revokedKids + $other->revokedKids, array_values(array_unique($problems)));
    }

    public function withProblem(string $problem): self
    {
        return new self($this->keys, $this->revokedKids, array_values(array_unique([...$this->problems, $problem])));
    }
}
