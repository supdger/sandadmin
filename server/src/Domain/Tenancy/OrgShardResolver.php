<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/** 单库多组织分片解析器：逻辑分片按组织隔离，物理连接在当前版本统一指到默认连接。 */
final class OrgShardResolver implements ShardResolverInterface
{
    public function shardKeyOf(RequestContextInterface $ctx): string
    {
        return $ctx->org()->shardKey();
    }

    public function connectionNameOf(string $shardKey): string
    {
        if ($shardKey !== self::DEFAULT_SHARD_KEY && preg_match('/\Aorg_[1-9][0-9]*\z/', $shardKey) !== 1) {
            throw new \InvalidArgumentException("未识别的分片键：{$shardKey}");
        }

        return self::DEFAULT_CONNECTION;
    }

    public function broadcastConnections(): array
    {
        return [self::DEFAULT_CONNECTION];
    }
}
