<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 熔断状态机（每 worker 实例内存态，不跨进程共享）：
 * closed 时任一次连接错误即 open；open 持续 openSeconds 后进 half-open，
 * half-open 每 probeIntervalMs 允许一次探针，连续 successesToClose 次成功关闭；
 * 关闭后 recoverySeconds 内是恢复窗口，调用方据此限速重建防恢复风暴。
 * DB 兜底用独立实例：三次连续故障开 10s，半开只准一次探针。
 */
final class CacheCircuit
{
    public const CLOSED = 'closed';
    public const OPEN = 'open';
    public const HALF_OPEN = 'half_open';

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private string $state = self::CLOSED;
    private float $openedAt = 0.0;
    private float $closedAt = 0.0;
    private float $lastProbeAt = 0.0;
    private int $probeSuccesses = 0;
    private int $consecutiveFailures = 0;
    private float $lastRebuildAt = 0.0;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     * @param int $failuresToOpen 连续几次故障开熔断；Redis 主路径是 1（任一次连接错误），DB 兜底是 3
     */
    public function __construct(
        ?callable $monotonicClock = null,
        private readonly int $openSeconds = 5,
        private readonly int $probeIntervalMs = 2000,
        private readonly int $successesToClose = 3,
        private readonly int $recoverySeconds = 10,
        private readonly int $failuresToOpen = 1,
    ) {
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
    }

    public function state(): string
    {
        $now = ($this->clock)();
        if ($this->state === self::OPEN && $now - $this->openedAt >= $this->openSeconds) {
            return self::HALF_OPEN;
        }

        return $this->state;
    }

    /** 当前是否允许正常读写（closed 或 half-open 探针窗口内）。 */
    public function isAvailable(): bool
    {
        $state = $this->state();

        return $state === self::CLOSED || $state === self::HALF_OPEN;
    }

    /** half-open 下探针许可：每 probeIntervalMs 一次；closed 恒 true。 */
    public function canProbe(): bool
    {
        $state = $this->state();
        if ($state === self::CLOSED) {
            return true;
        }
        if ($state === self::OPEN) {
            return false;
        }

        return (($this->clock)() - $this->lastProbeAt) * 1000 >= $this->probeIntervalMs;
    }

    public function reportProbeStarted(): void
    {
        $this->lastProbeAt = ($this->clock)();
    }

    public function reportSuccess(): void
    {
        $state = $this->state();
        $this->consecutiveFailures = 0;
        if ($state === self::HALF_OPEN) {
            $this->probeSuccesses++;
            if ($this->probeSuccesses >= $this->successesToClose) {
                $this->state = self::CLOSED;
                $this->closedAt = ($this->clock)();
                $this->probeSuccesses = 0;
            }
        }
    }

    public function reportFailure(): void
    {
        $this->consecutiveFailures++;
        if ($this->consecutiveFailures >= $this->failuresToOpen) {
            $this->state = self::OPEN;
            $this->openedAt = ($this->clock)();
            $this->probeSuccesses = 0;
        }
    }

    /** 关闭后的恢复窗口内：每 worker 每秒至多一次正常重建。 */
    public function inRecovery(): bool
    {
        return $this->state() === self::CLOSED
            && $this->closedAt > 0.0
            && (($this->clock)() - $this->closedAt) < $this->recoverySeconds;
    }

    /** 恢复窗口重建限速：窗口外恒 true，窗口内每秒一次。 */
    public function allowRebuild(): bool
    {
        if (!$this->inRecovery()) {
            return true;
        }
        $now = ($this->clock)();
        if ($now - $this->lastRebuildAt < 1.0) {
            return false;
        }
        $this->lastRebuildAt = $now;

        return true;
    }
}
