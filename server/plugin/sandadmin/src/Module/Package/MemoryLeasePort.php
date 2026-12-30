<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 内存版 L2 租约端口：支持并发争抢模拟、fence_token 递增与租约丢失故障注入。
 */
final class MemoryLeasePort implements LifecycleLeasePort
{
    private ?LifecycleLease $active = null;

    private int $nextFence = 0;

    private bool $revoked = false;

    public function __construct(private readonly string $ownerId = 'package-ops-memory-owner-0000001')
    {
    }

    public function acquire(int $ttlMs = LifecycleLease::DEFAULT_TTL_MS): ?LifecycleLease
    {
        if ($this->active !== null && !$this->revoked) {
            return null;
        }
        $this->nextFence++;
        $this->revoked = false;
        $this->active = new LifecycleLease(
            resourceKey: LifecycleLease::RESOURCE_KEY,
            ownerId: $this->ownerId,
            fenceToken: $this->nextFence,
            ttlMs: $ttlMs,
        );

        return $this->active;
    }

    public function renew(LifecycleLease $lease): LifecycleLease
    {
        if (!$this->verify($lease)) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease');
        }

        return $lease;
    }

    public function verify(LifecycleLease $lease): bool
    {
        return !$this->revoked
            && $this->active !== null
            && $this->active->ownerId === $lease->ownerId
            && $this->active->fenceToken === $lease->fenceToken;
    }

    public function guard(LifecycleLease $lease, object $transaction): void
    {
        if (!$this->verify($lease)) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease');
        }
    }

    public function fenced(LifecycleLease $lease, \Closure $write): mixed
    {
        if (!$this->verify($lease)) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease');
        }

        return $write->__invoke();
    }

    public function release(LifecycleLease $lease): void
    {
        if ($this->active !== null && $this->active->fenceToken === $lease->fenceToken) {
            $this->active = null;
        }
    }

    /** 故障注入：强行吊销当前租约以模拟 TTL 到期或被另一执行器接管。 */
    public function revokeActive(): void
    {
        $this->revoked = true;
    }

    /** 故障注入：预设另一执行器已占用租约以模拟并发锁竞争。 */
    public function occupyByOther(string $otherOwner = 'other-executor-owner-00000000001'): void
    {
        $this->nextFence++;
        $this->revoked = false;
        $this->active = new LifecycleLease(
            resourceKey: LifecycleLease::RESOURCE_KEY,
            ownerId: $otherOwner,
            fenceToken: $this->nextFence,
            ttlMs: LifecycleLease::DEFAULT_TTL_MS,
        );
    }

    public function currentFence(): int
    {
        return $this->nextFence;
    }
}
