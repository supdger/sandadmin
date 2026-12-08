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
     * 从受信任的编译期白名单配置文件加载并匹配数据集，禁止调用方自造白名单。
     *
     * @param array<string, mixed> $candidate 发布清单请求预热的数据集
     */
    public static function fromCompiledConfig(array $candidate): self
    {
        if (!is_file(dirname(__DIR__, 3) . '/config/cache-fallback.php')) {
            throw new \InvalidArgumentException('编译期缓存白名单配置不存在');
        }
        $config = require dirname(__DIR__, 3) . '/config/cache-fallback.php';
        if (!is_array($config) || !isset($config['allowlist']) || !is_array($config['allowlist']) || !array_is_list($config['allowlist'])) {
            throw new \InvalidArgumentException('编译期缓存白名单配置格式非法');
        }
        /** @var list<array<string, mixed>> $allowlist */
        $allowlist = $config['allowlist'];

        return self::fromAllowlist($allowlist, $candidate);
    }

    /**
     * 计算规范化全量预热数据集摘要（按 business_key 字典序排序，绑定每个键与载荷内容）。
     *
     * @param list<array<string, mixed>> $entries
     */
    public static function computeDatasetDigest(array $entries): string
    {
        $pairs = [];
        foreach ($entries as $entry) {
            $businessKey = $entry['business_key'] ?? null;
            $payload = $entry['payload'] ?? null;
            if (!is_string($businessKey) || $businessKey === '' || (!is_string($payload) && $payload !== null)) {
                throw new \InvalidArgumentException('预热条目必须是 business_key + string|null payload');
            }
            if (array_key_exists($businessKey, $pairs)) {
                throw new \InvalidArgumentException('预热业务键重复：' . $businessKey);
            }
            $pairs[$businessKey] = $payload;
        }
        ksort($pairs, SORT_STRING);
        $chunks = [];
        foreach ($pairs as $key => $payload) {
            $chunks[] = $key . "\0" . (is_string($payload) ? 'v:' . hash('sha256', $payload) : 'null') . "\n";
        }

        return 'sha256:' . hash('sha256', implode('', $chunks));
    }

    /**
     * @param list<array<string, mixed>> $allowlist 编译期 cache-fallback.php 的 allowlist 段
     * @param array<string, mixed> $candidate 发布清单请求预热的数据集
     */
    private static function fromAllowlist(array $allowlist, array $candidate): self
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
