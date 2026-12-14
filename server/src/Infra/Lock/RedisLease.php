<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * Redis 租约凭证：owner 与 32 字节随机 token 绑定，续租与释放
 * 必须经 Lua 比较 token，防止误放他人锁。本地截止按单调时钟保守提前，
 * 只用于提示调用方租约将尽，不构成排他依据。
 */
final class RedisLease
{
    private function __construct(
        private readonly LockResource $resource,
        private readonly string $ownerId,
        private readonly string $token,
        private readonly float $localDeadline,
    ) {
    }

    public static function create(LockResource $resource, string $ownerId, string $token, int $ttlMs, float $monotonicNow): self
    {
        if (strlen($token) !== 32) {
            throw new \InvalidArgumentException('Redis 租约 token 必须恰 32 字节');
        }

        return new self($resource, $ownerId, $token, $monotonicNow + $ttlMs / 1000.0);
    }

    public function resource(): LockResource
    {
        return $this->resource;
    }

    public function ownerId(): string
    {
        return $this->ownerId;
    }

    public function token(): string
    {
        return $this->token;
    }

    /** 单调时钟下的本地保守截止；超时后不得再凭本租约续租或释放。 */
    public function expired(float $monotonicNow): bool
    {
        return $monotonicNow >= $this->localDeadline;
    }
}
