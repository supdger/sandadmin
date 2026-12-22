<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 冻结加锁顺序守卫（P0-03 红线）：
 * 强制 L2 生命周期租约 -> L3 目标库迁移锁 -> 释放 L3 -> L4 装配发布切换 -> 校验 L2 -> 释放 L2。
 * 任何违序加锁（如持 L3 时申请 L2、未释放 L3 进入 L4、L2 丢失后继续发布）一律即时拒绝。
 */
final class LifecycleLockGuard
{
    private ?LifecycleLease $lease = null;

    private bool $migrationHeld = false;

    private bool $publishHeld = false;

    /** @var list<string> */
    private array $trace = [];

    public function __construct(private readonly LifecycleLeasePort $leasePort)
    {
    }

    public function acquireLease(int $ttlMs = LifecycleLease::DEFAULT_TTL_MS): LifecycleLease
    {
        if ($this->migrationHeld || $this->publishHeld) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, 'lock', ['L2_AFTER_L3_OR_L4']);
        }
        if ($this->lease !== null) {
            return $this->lease;
        }
        $lease = $this->leasePort->acquire($ttlMs);
        if ($lease === null) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_BUSY, 'lease', ['L2_BUSY']);
        }
        $this->lease = $lease;
        $this->trace[] = 'acquire:L2:' . $lease->fenceToken;

        return $lease;
    }

    public function assertLeaseValid(): LifecycleLease
    {
        if ($this->lease === null || !$this->leasePort->verify($this->lease)) {
            $this->trace[] = 'lost:L2';
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease', ['L2_LOST']);
        }
        $this->trace[] = 'verify:L2:' . $this->lease->fenceToken;

        return $this->lease;
    }

    public function enterMigration(?MigrationPort $migrationPort = null, string $connectionName = 'default'): void
    {
        $this->assertLeaseValid();
        if ($this->publishHeld) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, 'lock', ['L3_AFTER_L4']);
        }
        if ($this->migrationHeld) {
            return;
        }
        if ($migrationPort !== null) {
            $migrationPort->acquireLock($connectionName);
        }
        $this->migrationHeld = true;
        $this->trace[] = 'acquire:L3';
    }

    public function leaveMigration(?MigrationPort $migrationPort = null, string $connectionName = 'default'): void
    {
        if (!$this->migrationHeld) {
            return;
        }
        try {
            if ($migrationPort !== null) {
                $migrationPort->releaseLock($connectionName);
            }
        } finally {
            $this->migrationHeld = false;
            $this->trace[] = 'release:L3';
        }
    }

    public function enterPublish(): void
    {
        $this->assertLeaseValid();
        if ($this->migrationHeld) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, 'lock', ['L4_WHILE_L3_HELD']);
        }
        $this->publishHeld = true;
        $this->trace[] = 'acquire:L4';
    }

    public function leavePublish(): void
    {
        if (!$this->publishHeld) {
            return;
        }
        $this->publishHeld = false;
        $this->trace[] = 'release:L4';
    }

    public function releaseLease(): void
    {
        if ($this->lease === null) {
            return;
        }
        $current = $this->lease;
        $this->lease = null;
        $this->publishHeld = false;
        $this->migrationHeld = false;
        try {
            $this->leasePort->release($current);
        } finally {
            $this->trace[] = 'release:L2:' . $current->fenceToken;
        }
    }

    public function currentLease(): ?LifecycleLease
    {
        return $this->lease;
    }

    /** @return list<string> */
    public function trace(): array
    {
        return $this->trace;
    }
}
