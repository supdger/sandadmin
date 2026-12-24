<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;
use Doctrine\DBAL\Connection;

/**
 * 数据库版 L2 租约适配器：直连 N03 DatabaseLeaseLock（资源键 host.plugin.lifecycle）。
 */
final class DbalLeasePort implements LifecycleLeasePort
{
    private ?DatabaseLease $bound = null;

    public function __construct(
        private readonly DatabaseLeaseLock $lock,
        private readonly LockResource $resource,
    ) {
    }

    public function acquire(int $ttlMs = LifecycleLease::DEFAULT_TTL_MS): ?LifecycleLease
    {
        try {
            $lease = $this->lock->acquire($this->resource, $ttlMs);
        } catch (LockUnavailable $error) {
            throw new LifecycleException(
                ErrorCodeRegistry::LIFECYCLE_LEASE_LOST,
                'lease',
                [$error->getMessage()],
                false,
                $error,
            );
        }
        if ($lease === null) {
            return null;
        }
        $this->bound = $lease;

        return new LifecycleLease(
            resourceKey: $lease->resource()->key(),
            ownerId: $lease->ownerId(),
            fenceToken: $lease->fenceToken(),
            ttlMs: $ttlMs,
        );
    }

    public function renew(LifecycleLease $lease): LifecycleLease
    {
        if ($this->bound === null || $this->bound->fenceToken() !== $lease->fenceToken) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease');
        }
        try {
            $this->bound = $this->lock->renew($this->bound);
        } catch (LockUnavailable $error) {
            $this->bound = null;
            throw new LifecycleException(
                ErrorCodeRegistry::LIFECYCLE_LEASE_LOST,
                'lease',
                [$error->getMessage()],
                false,
                $error,
            );
        }

        return $lease;
    }

    public function verify(LifecycleLease $lease): bool
    {
        if ($this->bound === null || $this->bound->fenceToken() !== $lease->fenceToken) {
            return false;
        }
        return $this->lock->verify($this->bound);
    }

    public function guard(LifecycleLease $lease, object $transaction): void
    {
        if (!$transaction instanceof Connection
            || $this->bound === null
            || $this->bound->fenceToken() !== $lease->fenceToken) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease');
        }
        try {
            $this->lock->guard($this->bound, $transaction);
        } catch (LockUnavailable $error) {
            $this->bound = null;
            throw new LifecycleException(
                ErrorCodeRegistry::LIFECYCLE_LEASE_LOST,
                'lease',
                [$error->getMessage()],
                false,
                $error,
            );
        }
    }

    public function release(LifecycleLease $lease): void
    {
        if ($this->bound === null || $this->bound->fenceToken() !== $lease->fenceToken) {
            return;
        }
        $current = $this->bound;
        $this->bound = null;
        try {
            $this->lock->release($current);
        } catch (LockUnavailable) {
            // 释放阶段遇到会话失效由上层状态核验决定，不吞掉主错误
        }
    }
}
