<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 生命周期租约可靠续租器：
 * - 按策略周期（默认 5 秒）续租并刷新心跳，超 15 秒无心跳触发告警标记；
 * - 阻塞长 DDL 期间通过独立 LeaseKeeperInterface 通道维持租约；
 * - 一旦检测到过期或 fence 易主，立即标记失权并永久阻止旧执行器继续提交或激活。
 */
final class LeaseRenewer
{
    private DatabaseLease $currentLease;

    private float $lastRenewedAt;

    private float $lastHeartbeatAt;

    private int $renewCount = 0;

    private int $failureCount = 0;

    private bool $lost = false;

    private ?string $lostReason = null;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     */
    public function __construct(
        private readonly LeaseBackendInterface $backend,
        DatabaseLease $initialLease,
        private readonly LifecycleLeasePolicy $policy,
        private readonly ?LeaseKeeperInterface $keeper = null,
        ?callable $monotonicClock = null,
    ) {
        $this->currentLease = $initialLease;
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
        $now = ($this->clock)();
        $this->lastRenewedAt = $now;
        $this->lastHeartbeatAt = $now;
    }

    public function lease(): DatabaseLease
    {
        return $this->currentLease;
    }

    public function status(): RenewalStatus
    {
        $now = ($this->clock)();
        $heartbeatAgeMs = (int) round(($now - $this->lastHeartbeatAt) * 1000.0);
        $warning = $heartbeatAgeMs >= $this->policy->heartbeatWarnMs;

        return new RenewalStatus(
            lease: $this->currentLease,
            lastRenewedAt: $this->lastRenewedAt,
            lastHeartbeatAt: $this->lastHeartbeatAt,
            renewCount: $this->renewCount,
            failureCount: $this->failureCount,
            lost: $this->lost,
            lostReason: $this->lostReason,
            heartbeatWarning: $warning,
        );
    }

    /**
     * 断言租约尚未失权且未超本地保守截止；失权即抛 LockUnavailable。
     *
     * @throws LockUnavailable
     */
    public function assertAlive(): DatabaseLease
    {
        if ($this->lost) {
            throw new LockUnavailable(
                $this->lostReason ?? 'expired',
                '执行租约已失权，禁止继续推进或写成功状态',
            );
        }
        $now = ($this->clock)();
        if ($this->currentLease->expired($now)) {
            $this->markLost('expired');
            throw new LockUnavailable('expired', '执行租约本地保守截止已过，判定失权');
        }

        return $this->currentLease;
    }

    /**
     * 合作式续租检查点：达到续租间隔或进入续租窗口时向权威后端续租。
     *
     * @throws LockUnavailable
     */
    public function tick(bool $force = false): DatabaseLease
    {
        $this->assertAlive();
        $now = ($this->clock)();
        $elapsedMs = ($now - $this->lastRenewedAt) * 1000.0;
        if (!$force && $elapsedMs < $this->policy->renewIntervalMs && !$this->currentLease->shouldRenew($now)) {
            return $this->currentLease;
        }

        return $this->performRenew();
    }

    /**
     * 阻塞长任务（如长 DDL）期间保持租约：优先使用独立 LeaseKeeperInterface 通道。
     * 任务返回后强制复核存活状态——若阻塞期间已失权，直接拒绝后续步骤。
     *
     * @template T
     * @param callable(): T $blockingWork
     * @return T
     * @throws LockUnavailable
     */
    public function runProtected(callable $blockingWork): mixed
    {
        $this->assertAlive();
        $work = \Closure::fromCallable($blockingWork);
        if ($this->keeper === null) {
            $result = $work->__invoke();
            $this->assertAlive();

            return $result;
        }

        $renewTick = function (): void {
            if ($this->lost) {
                return;
            }
            try {
                $this->tick(true);
            } catch (LockUnavailable $error) {
                $this->failureCount++;
                if (in_array($error->reason(), ['expired', 'fence_mismatch', 'session_mismatch'], true)) {
                    $this->markLost($error->reason());
                }
            }
        };

        $result = $this->keeper->runWhileKeeping($work, $renewTick);
        $this->assertAlive();

        return $result;
    }

    /** @throws LockUnavailable */
    private function performRenew(): DatabaseLease
    {
        try {
            $renewed = $this->backend->renew($this->currentLease);
        } catch (LockUnavailable $error) {
            $this->failureCount++;
            if (in_array($error->reason(), ['expired', 'fence_mismatch', 'session_mismatch'], true)) {
                $this->markLost($error->reason());
            }
            throw $error;
        }

        $now = ($this->clock)();
        $this->currentLease = $renewed;
        $this->lastRenewedAt = $now;
        $this->lastHeartbeatAt = $now;
        $this->renewCount++;
        $this->failureCount = 0;

        return $renewed;
    }

    /** 权威存储已证明失权后永久标记，防止调用方捕获异常后继续用旧许可重试。 */
    public function markLost(string $reason): void
    {
        $this->lost = true;
        $this->lostReason = $reason;
    }
}
