<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/**
 * 多组织部署的组织上下文。组织号进缓存/存储前缀，分片键只用于连接路由，
 * 不把分片名拼进业务键（缓存键逻辑归属业务，不随分库迁移改写）。
 */
final class ScopedOrgContext implements OrgContextInterface
{
    private const SHARD_PATTERN = '/\A[a-z][a-z0-9_-]{0,62}\z/';

    public function __construct(
        private readonly int $orgId,
        private readonly string $shardKey = ShardResolverInterface::DEFAULT_SHARD_KEY,
    ) {
        if ($this->orgId < 1) {
            throw new \InvalidArgumentException('组织号必须 ≥ 1');
        }
        if (preg_match(self::SHARD_PATTERN, $this->shardKey) !== 1) {
            throw new \InvalidArgumentException('分片键格式不正确');
        }
    }

    public function orgId(): int
    {
        return $this->orgId;
    }

    public function shardKey(): string
    {
        return $this->shardKey;
    }

    public function cachePrefix(): string
    {
        return 'org:' . $this->orgId . ':';
    }

    public function storagePrefix(): string
    {
        return 'org/' . $this->orgId . '/';
    }
}
