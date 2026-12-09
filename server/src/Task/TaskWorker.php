<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\ProcessDatabase;
use Workerman\Timer;

/**
 * 任务 worker：webman 自定义进程入口，周期性认领并执行任务。
 * 收到 stop/reload 后停止认领新任务；已在执行的任务继续到安全终点，
 * 已认领但尚未进入 handler 的任务归还租约。超时强退时不覆盖状态，
 * 由租约过期回收保证不丢单。
 */
final class TaskWorker
{
    private ?TaskWorkerControl $control = null;

    private ?int $timerId = null;

    public function onWorkerStart(object $worker): void
    {
        if (!class_exists(Timer::class)) {
            throw new TaskStorageException('TaskWorker 需要 Workerman\\Timer，请在 webman 进程内启动');
        }
        $config = $this->config();
        $control = $this->control();
        $this->timerId = Timer::add(
            (float) $config->pollInterval,
            function () use ($config, $control): void {
                $this->tick($config->maxBatch, $control);
            }
        );
    }

    public function onWorkerStop(object $worker): void
    {
        $control = $this->control();
        $control->beginShutdown();
        if ($control->inFlight() === 0) {
            $this->cancelTimer();
        }
    }

    public function onWorkerReload(object $worker): void
    {
        $control = $this->control();
        $control->beginShutdown();
        if ($control->inFlight() === 0) {
            $this->cancelTimer();
        }
    }

    /** 供测试与 timer 回调共用的单轮入口。 */
    public function tick(int $maxBatch, ?TaskWorkerControl $control = null): void
    {
        $control ??= $this->control();
        if ($control->isDraining() && !$control->shouldWait()) {
            $this->cancelTimer();

            return;
        }
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->beginUse();
            $runtime = TaskRuntime::fromWebman();
            if ($runtime === null) {
                return;
            }
            for ($index = 0; $index < $maxBatch; $index++) {
                if (!$control->canClaim()) {
                    break;
                }
                $claimed = $runtime->executor->claim();
                if ($claimed === null) {
                    break;
                }
                if ($control->isDraining()) {
                    // stop/reload 与认领竞速：还没进 handler 就不算开始执行，
                    // 原持锁者主动归还，避免等待整个租约期。
                    if ($claimed->leaseToken === null) {
                        throw new TaskStorageException(ErrorText::detail('task_claim_lease_token_missing'));
                    }
                    $runtime->store->releaseLease($claimed->publicId, $claimed->leaseToken, (new SystemClock())->now());
                    break;
                }
                $control->beginTask();
                try {
                    $runtime->executor->runClaimed($claimed);
                } finally {
                    $control->endTask();
                }
            }
            $database?->assertNoTransaction();
        } catch (\Throwable $exception) {
            // 连接可能已断开：下个周期重建运行时，ProcessDatabase 负责探活重连
            error_log('task_worker tick 异常 ' . $exception::class . ': ' . $exception->getMessage());
        }
    }

    private function control(): TaskWorkerControl
    {
        if (!$this->control instanceof TaskWorkerControl) {
            $this->control = new TaskWorkerControl($this->config()->drainTimeoutSeconds);
        }

        return $this->control;
    }

    private function cancelTimer(): void
    {
        if ($this->timerId !== null && class_exists(Timer::class)) {
            Timer::del($this->timerId);
            $this->timerId = null;
        }
    }

    private function config(): TaskConfig
    {
        $raw = function_exists('config') ? config('task') : null;

        return TaskConfig::fromArray(is_array($raw) ? $raw : []);
    }
}
