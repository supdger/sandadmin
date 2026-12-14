<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/** 数据库组织上下文：默认组织沿用单组织键，其他组织使用绑定组织号的缓存/存储前缀。 */
final class DatabaseOrgContext implements OrgContextInterface
{
    public function __construct(
        private readonly int $orgId,
        private readonly string $orgKey,
    ) {
        if ($this->orgId < 1) {
            throw new \InvalidArgumentException('组织号必须 ≥ 1');
        }
        if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $this->orgKey) !== 1) {
            throw new \InvalidArgumentException('组织键格式不正确');
        }
    }

    public function orgId(): int
    {
        return $this->orgId;
    }

    public function shardKey(): string
    {
        if ($this->orgId === SingleOrgContext::DEFAULT_ORG_ID && $this->orgKey === ShardResolverInterface::DEFAULT_SHARD_KEY) {
            return ShardResolverInterface::DEFAULT_SHARD_KEY;
        }

        return $this->orgKey;
    }

    public function cachePrefix(): string
    {
        if ($this->orgId === SingleOrgContext::DEFAULT_ORG_ID && $this->orgKey === ShardResolverInterface::DEFAULT_SHARD_KEY) {
            return 'default:';
        }

        return 'org:' . $this->orgId . ':';
    }

    public function storagePrefix(): string
    {
        if ($this->orgId === SingleOrgContext::DEFAULT_ORG_ID && $this->orgKey === ShardResolverInterface::DEFAULT_SHARD_KEY) {
            return 'default/';
        }

        return 'org/' . $this->orgId . '/';
    }
}
