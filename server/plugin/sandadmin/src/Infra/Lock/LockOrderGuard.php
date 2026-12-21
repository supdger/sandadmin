<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * L0–L4 全局锁顺序守卫与禁止行为检查器（每执行实例独占，禁止静态状态）。
 * 强制 L0→L1→L2→L3→L4 顺序获取、逆序释放；拦截宿主事务内等迁移锁、
 * 宿主迁移回调插件锁、多目标命名连接乱序加锁与未释 L3 即进 L4。
 */
final class LockOrderGuard
{
    /** @var array<int, list<string>> 已持有层级 => 作用域键列表 */
    private array $held = [];

    private bool $hostTxActive = false;

    private bool $hostMigrating = false;

    public function __construct(
        private readonly bool $bootstrapMode = false,
    ) {
    }

    public function isBootstrapMode(): bool
    {
        return $this->bootstrapMode;
    }

    public function markHostTransaction(bool $active): void
    {
        $this->hostTxActive = $active;
    }

    public function markHostMigration(bool $active): void
    {
        $this->hostMigrating = $active;
    }

    public function isHolding(LockLevel $level): bool
    {
        return isset($this->held[$level->value]) && $this->held[$level->value] !== [];
    }

    /** @return list<LockLevel> */
    public function heldLevels(): array
    {
        $levels = [];
        foreach (LockLevel::cases() as $level) {
            if ($this->isHolding($level)) {
                $levels[] = $level;
            }
        }

        return $levels;
    }

    /**
     * 校验当前是否允许获取指定层级的锁，不改变持有状态。
     *
     * @throws LockUnavailable 违反锁顺序或触发禁止行为时
     */
    public function assertCanAcquire(LockLevel $level, string $scopeKey = ''): void
    {
        if ($this->hostTxActive && $level === LockLevel::L3MigrationLock) {
            throw new LockUnavailable(
                'forbidden_host_tx',
                '禁止在持有宿主业务事务时等待迁移锁（L3）',
            );
        }

        if ($this->hostMigrating && $level === LockLevel::L2LifecycleLease) {
            throw new LockUnavailable(
                'forbidden_host_callback',
                '禁止在宿主迁移执行中回调插件生命周期锁（L2）',
            );
        }

        foreach (array_keys($this->held) as $heldRank) {
            if ($this->held[$heldRank] === []) {
                continue;
            }
            if ($heldRank > $level->value) {
                $heldLevel = LockLevel::from($heldRank);
                throw new LockUnavailable(
                    'order_violation',
                    sprintf('禁止反向加锁：已持有 %s，不得再获取 %s', $heldLevel->label(), $level->label()),
                );
            }
        }

        if ($level === LockLevel::L3MigrationLock) {
            if (!$this->bootstrapMode && !$this->isHolding(LockLevel::L2LifecycleLease)) {
                throw new LockUnavailable(
                    'order_violation',
                    '非首次安装模式下，获取 L3 迁移锁前必须先持有 L2 生命周期租约',
                );
            }
            $this->assertMigrationTargetOrder($scopeKey);
        }

        if ($level === LockLevel::L4ReleaseSwitch) {
            if ($this->bootstrapMode) {
                throw new LockUnavailable(
                    'order_violation',
                    '首次安装引导模式不进入 L4 发布切换锁',
                );
            }
            if (!$this->isHolding(LockLevel::L2LifecycleLease)) {
                throw new LockUnavailable(
                    'order_violation',
                    '获取 L4 发布切换锁前必须持有 L2 生命周期租约',
                );
            }
            if ($this->isHolding(LockLevel::L3MigrationLock)) {
                throw new LockUnavailable(
                    'order_violation',
                    '进入 L4 发布切换前必须先释放 L3 迁移锁',
                );
            }
        }
    }

    /**
     * 登记进入指定锁层级。
     *
     * @throws LockUnavailable
     */
    public function enter(LockLevel $level, string $scopeKey = ''): void
    {
        $this->assertCanAcquire($level, $scopeKey);
        $scopes = $this->held[$level->value] ?? [];
        if (in_array($scopeKey, $scopes, true)) {
            throw new LockUnavailable(
                'duplicate_lock',
                sprintf('同一作用域重复加锁：%s(%s)', $level->label(), $scopeKey),
            );
        }
        $scopes[] = $scopeKey;
        $this->held[$level->value] = $scopes;
    }

    /**
     * 登记离开指定锁层级；若尚有更高层级未释放则拒绝。
     *
     * @throws LockUnavailable
     */
    public function leave(LockLevel $level, string $scopeKey = ''): void
    {
        foreach (array_keys($this->held) as $heldRank) {
            if ($this->held[$heldRank] !== [] && $heldRank > $level->value) {
                $higher = LockLevel::from($heldRank);
                throw new LockUnavailable(
                    'release_order_violation',
                    sprintf('禁止逆序外释放：尚未释放 %s，不得先释放 %s', $higher->label(), $level->label()),
                );
            }
        }

        $scopes = $this->held[$level->value] ?? [];
        $index = array_search($scopeKey, $scopes, true);
        if ($index === false) {
            return;
        }
        array_splice($scopes, (int) $index, 1);
        if ($scopes === []) {
            unset($this->held[$level->value]);
        } else {
            $this->held[$level->value] = $scopes;
        }
    }

    /** 多个插件命名连接加 L3 锁必须按目标标识严格字典序递增，防止交叉死锁。 */
    private function assertMigrationTargetOrder(string $scopeKey): void
    {
        $existing = $this->held[LockLevel::L3MigrationLock->value] ?? [];
        if ($existing === []) {
            return;
        }
        $lastTarget = $existing[count($existing) - 1];
        if (strcmp($scopeKey, $lastTarget) <= 0) {
            throw new LockUnavailable(
                'target_order_violation',
                sprintf(
                    '多目标迁移锁必须按字典序递增获取（已持有 %s，拒绝乱序获取 %s）',
                    $lastTarget,
                    $scopeKey,
                ),
            );
        }
    }
}
