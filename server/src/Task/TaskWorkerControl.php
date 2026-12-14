<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Application\Error\ErrorText;

/**
 * task_worker 停机状态机。对象只存 worker 生命周期状态，不存任务载荷；
 * 收到停机/重载后停止认领新任务，已在执行的任务继续到安全终点，
 * 已认领但未开始的任务由 worker 调 releaseLease 归还队列。
 */
final class TaskWorkerControl
{
    private bool $draining = false;

    private int $inFlight = 0;

    private ?float $drainStartedAt = null;

    public function __construct(private readonly int $timeoutSeconds)
    {
        if ($timeoutSeconds < 1) {
            throw new InvalidTaskException(ErrorText::detail('shutdown_wait_positive_integer_seconds_required'));
        }
    }

    public function beginShutdown(): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        $this->drainStartedAt = microtime(true);
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    public function canClaim(): bool
    {
        return !$this->draining;
    }

    public function beginTask(): void
    {
        $this->inFlight++;
    }

    public function endTask(): void
    {
        $this->inFlight = max(0, $this->inFlight - 1);
    }

    public function inFlight(): int
    {
        return $this->inFlight;
    }

    public function drainTimedOut(): bool
    {
        if (!$this->draining || $this->drainStartedAt === null) {
            return false;
        }

        return microtime(true) - $this->drainStartedAt >= $this->timeoutSeconds;
    }

    /** 停机时是否还要留在事件循环里等在途任务。 */
    public function shouldWait(): bool
    {
        return $this->draining && $this->inFlight > 0 && !$this->drainTimedOut();
    }
}
