<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Task\TaskWorkerControl;
use Workerman\Timer;

/**
 * scheduler_worker 自定义进程。stop/reload 后不再认领新调度；
 * 已在执行的调度继续到安全终点，超时强退不覆盖状态，由数据库租约过期接管。
 */
final class ScheduleWorker
{
    private ?TaskWorkerControl $control = null;

    private ?int $timerId = null;

    private bool $running = false;

    public function onWorkerStart(object $worker): void
    {
        if (!class_exists(Timer::class)) {
            throw new InvalidScheduleException('ScheduleWorker 需要 Workerman\\Timer，请在 webman 进程内启动');
        }
        $config = $this->config();
        $control = $this->control();
        $this->timerId = Timer::add((float) $config->pollInterval, function () use ($control): void {
            $this->tick($control);
        });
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

    public function tick(?TaskWorkerControl $control = null): void
    {
        $control ??= $this->control();
        if ($control->isDraining()) {
            if (!$control->shouldWait()) {
                $this->cancelTimer();
            }

            return;
        }
        if ($this->running) {
            return;
        }
        $this->running = true;
        $control->beginTask();
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->beginUse();
            $runtime = ScheduleRuntime::fromWebman();
            $runtime?->engine->tick();
            $database?->assertNoTransaction();
        } catch (\Throwable $exception) {
            error_log('scheduler_worker tick 异常 ' . $exception::class . ': ' . $exception->getMessage());
        } finally {
            $control->endTask();
            $this->running = false;
            if ($control->isDraining() && $control->inFlight() === 0) {
                $this->cancelTimer();
            }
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

    private function config(): ScheduleConfig
    {
        $raw = function_exists('config') ? config('schedule') : null;

        return ScheduleConfig::fromArray(is_array($raw) ? $raw : []);
    }
}
