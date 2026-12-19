<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 缓存键：预映像为长度前缀编码的部署、所属域、命名空间、schema 版本、
 * 数据版本及固定字段顺序的业务键。DB 存原始 SHA-256（32 字节），
 * Redis 键为 sand:cache:<domain>:<sha256hex>。键一旦发出不可变。
 */
final class CacheKey
{
    private function __construct(
        private readonly string $deployment,
        private readonly string $domain,
        private readonly string $namespace,
        private readonly string $schemaVersion,
        private readonly string $dataVersion,
        private readonly string $businessKey,
    ) {
    }

    public static function create(
        string $deployment,
        string $domain,
        string $namespace,
        string $schemaVersion,
        string $dataVersion,
        string $businessKey,
    ): self {
        foreach (['deployment' => $deployment, 'domain' => $domain, 'namespace' => $namespace] as $field => $value) {
            if (preg_match('/^[a-z][a-z0-9]*(?:[-_][a-z0-9]+)*$/', $value) !== 1) {
                throw new \InvalidArgumentException('缓存键 ' . $field . ' 非法：' . $value);
            }
        }
        if ($schemaVersion === '' || $dataVersion === '') {
            throw new \InvalidArgumentException('缓存键版本段不得为空');
        }
        if ($businessKey === '' || strlen($businessKey) > 512) {
            throw new \InvalidArgumentException('缓存业务键为空或超过 512 字节');
        }

        return new self($deployment, $domain, $namespace, $schemaVersion, $dataVersion, $businessKey);
    }

    public function domain(): string
    {
        return $this->domain;
    }

    public function schemaVersion(): string
    {
        return $this->schemaVersion;
    }

    public function dataVersion(): string
    {
        return $this->dataVersion;
    }

    public function businessKey(): string
    {
        return $this->businessKey;
    }

    /** 长度前缀编码的预映像：每段 4 字节大端长度 + 原始字节，固定字段顺序。 */
    public function preimage(): string
    {
        $out = '';
        foreach ([$this->deployment, $this->domain, $this->namespace, $this->schemaVersion, $this->dataVersion, $this->businessKey] as $part) {
            $out .= pack('N', strlen($part)) . $part;
        }

        return $out;
    }

    /** DB 存储的 32 字节二进制摘要。 */
    public function digest(): string
    {
        return hash('sha256', $this->preimage(), true);
    }

    public function redisKey(): string
    {
        return 'sand:cache:' . $this->domain . ':' . hash('sha256', $this->preimage());
    }
}
