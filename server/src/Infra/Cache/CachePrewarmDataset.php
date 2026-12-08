<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 已签核的预热数据集：只能从编译白名单原文逐项匹配构造。
 * 预热入口不接收入参临时拼出的白名单条目，防止把未评审数据集塞进 DB 兜底副本。
 */
final class CachePrewarmDataset
{
    private const REQUIRED_FIELDS = [
        'domain',
        'schema_version',
        'release_version',
        'dataset_digest',
        'max_entries',
        'max_bytes',
    ];

    /** @param array{domain: string, schema_version: string, release_version: string, dataset_digest: string, max_entries: int, max_bytes: int} $entry */
    private function __construct(private readonly array $entry)
    {
    }

    /**
     * @param list<array<string, mixed>> $allowlist 编译期 cache-fallback.php 的 allowlist 段
     * @param array<string, mixed> $candidate 发布清单请求预热的数据集
     */
    public static function fromAllowlist(array $allowlist, array $candidate): self
    {
        self::assertShape($candidate);
        foreach ($allowlist as $approved) {
            if (self::sameEntry($approved, $candidate)) {
                return new self([
                    'domain' => $candidate['domain'],
                    'schema_version' => $candidate['schema_version'],
                    'release_version' => $candidate['release_version'],
                    'dataset_digest' => $candidate['dataset_digest'],
                    'max_entries' => $candidate['max_entries'],
                    'max_bytes' => $candidate['max_bytes'],
                ]);
            }
        }

        throw new \InvalidArgumentException('预热数据集不在已签核白名单内');
    }

    /** @return array{domain: string, schema_version: string, release_version: string, dataset_digest: string, max_entries: int, max_bytes: int} */
    public function entry(): array
    {
        return $this->entry;
    }

    public function maxEntries(): int
    {
        return $this->entry['max_entries'];
    }

    public function maxBytes(): int
    {
        return $this->entry['max_bytes'];
    }

    public function releaseVersion(): string
    {
        return $this->entry['release_version'];
    }

    public function datasetDigest(): string
    {
        return $this->entry['dataset_digest'];
    }

    /**
     * @param array<string, mixed> $candidate
     * @phpstan-assert array{domain: string, schema_version: string, release_version: string, dataset_digest: string, max_entries: int, max_bytes: int} $candidate
     */
    private static function assertShape(array $candidate): void
    {
        $keys = array_keys($candidate);
        sort($keys);
        $required = self::REQUIRED_FIELDS;
        sort($required);
        if ($keys !== $required) {
            throw new \InvalidArgumentException('预热数据集字段必须与签核白名单六项完全一致');
        }
        foreach (['domain', 'schema_version', 'release_version', 'dataset_digest'] as $field) {
            $value = $candidate[$field];
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException('预热数据集 ' . $field . ' 不能为空');
            }
        }
        foreach (['max_entries', 'max_bytes'] as $field) {
            if (!is_int($candidate[$field]) || $candidate[$field] < 1) {
                throw new \InvalidArgumentException('预热数据集 ' . $field . ' 必须是正整数');
            }
        }
    }

    /**
     * @param array<string, mixed> $approved
     * @param array<string, mixed> $candidate
     */
    private static function sameEntry(array $approved, array $candidate): bool
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (!array_key_exists($field, $approved) || $approved[$field] !== $candidate[$field]) {
                return false;
            }
        }

        return true;
    }
}
