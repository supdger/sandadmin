<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Sandadmin\Infra\Migration\MigrationLock;

/**
 * N02 MigrationLock 的只读组合桥接：零侵入复用固定物理会话迁移锁，
 * 在会话失权后锁定为损坏状态，禁止通过自动重连继续使用已丢失的迁移会话。
 */
final class MigrationLockBridge implements MigrationGateInterface
{
    private bool $held = false;

    private bool $sessionBroken = false;

    public function __construct(
        private readonly MigrationLock $migrationLock,
        private readonly string $targetId,
    ) {
        if ($targetId === '') {
            throw new \InvalidArgumentException('迁移锁目标标识不能为空');
        }
    }

    public function targetIdentity(): string
    {
        return $this->targetId;
    }

    public function acquire(): void
    {
        if ($this->sessionBroken) {
            throw new LockUnavailable('session_broken', '迁移锁物理会话已损坏，禁止通过重连继续使用：' . $this->targetId);
        }
        $this->migrationLock->acquire();
        $this->held = true;
    }

    public function assertOwnership(): void
    {
        if ($this->sessionBroken) {
            throw new LockUnavailable('session_broken', '迁移锁物理会话已损坏，禁止继续执行：' . $this->targetId);
        }
        if (!$this->held) {
            throw new LockUnavailable('migration_unheld', '尚未持有目标库迁移锁：' . $this->targetId);
        }
        try {
            $this->migrationLock->assertOwnership();
        } catch (\Throwable $error) {
            $this->held = false;
            $this->sessionBroken = true;
            throw new LockUnavailable(
                'session_broken',
                '迁移锁持有权复核失败，禁止通过自动重连继续：' . $error->getMessage(),
                $error,
            );
        }
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        try {
            $this->migrationLock->release();
        } finally {
            $this->held = false;
        }
    }

    public function isHeld(): bool
    {
        return $this->held && !$this->sessionBroken;
    }
}
