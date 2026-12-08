<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 白名单预热键：只有 cache-fallback.php 静态登记过的展示数据集才能构造。
 * schema_version 与 dataset_digest（数据版本）进键预映像——同一版本的
 * 内容变更必须发布新版本，错版本的键算出的摘要在 DB 里不存在，自然不可读。
 * 鉴权、用户隐私、会话、幂等、用户可编辑实时字典拒登，构造入口不区分语义，
 * 拒登责任在登记评审与配置审计。
 */
final class PreparedCacheKey
{
    /** 激活哨兵业务键：预热整批校验通过后写入，兜底读先核哨兵再认数据行。 */
    public const ACTIVATION_SENTINEL = "\x00activation";

    private function __construct(
        private readonly CacheKey $key,
        private readonly string $deployment,
        private readonly string $domain,
        private readonly string $namespace,
        private readonly string $releaseVersion,
        private readonly string $datasetDigest,
    ) {
    }

    /**
     * @param array{domain?: mixed, schema_version?: mixed, release_version?: mixed, dataset_digest?: mixed} $allowEntry
     *        cache-fallback.php 里匹配到的白名单条目
     */
    public static function create(array $allowEntry, string $deployment, string $namespace, string $businessKey): self
    {
        $domain = $allowEntry['domain'] ?? null;
        $schemaVersion = $allowEntry['schema_version'] ?? null;
        $releaseVersion = $allowEntry['release_version'] ?? null;
        $datasetDigest = $allowEntry['dataset_digest'] ?? null;
        if (
            !is_string($domain)
            || !is_string($schemaVersion)
            || !is_string($releaseVersion)
            || $releaseVersion === ''
            || !is_string($datasetDigest)
            || $datasetDigest === ''
        ) {
            throw new \InvalidArgumentException('白名单条目缺少 domain/schema_version/release_version/dataset_digest');
        }

        return new self(
            CacheKey::create($deployment, $domain, $namespace, $schemaVersion, $datasetDigest, $businessKey),
            $deployment,
            $domain,
            $namespace,
            $releaseVersion,
            $datasetDigest,
        );
    }

    public function key(): CacheKey
    {
        return $this->key;
    }

    public function domain(): string
    {
        return $this->domain;
    }

    public function releaseVersion(): string
    {
        return $this->releaseVersion;
    }

    public function datasetDigest(): string
    {
        return $this->datasetDigest;
    }

    /**
     * 同发布版本唯一激活哨兵键：以 release_version 为维度，不包含 dataset_digest。
     * 同一发布版本发生缩集（如 A+B -> A）重跑预热时，先撤掉并覆写同一激活记录，
     * 彻底失效旧摘要下的所有残留键，防止旧 B 继续可读。
     */
    public function activationKey(): CacheKey
    {
        return CacheKey::create(
            $this->deployment,
            $this->domain,
            $this->namespace,
            $this->key->schemaVersion(),
            $this->releaseVersion,
            self::ACTIVATION_SENTINEL,
        );
    }
}
