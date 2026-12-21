<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\ProcessDatabase;


/**
 * 任务 worker：webman 自定义进程入口，周期性认领并执行任务。
 * 不创建表结构——sand_system_task_run 由基线迁移负责。
 */
final class TaskWorker
{
    private bool $draining = false;

    private float $runtimeRetryAt = 0.0;

    private ?string $runtimeFailure = null;

    public function onWorkerStart(object $worker): void
    {
        $this->event('task_worker_start');
        if (!class_exists(\Workerman\Timer::class)) {
            throw new TaskStorageException('TaskWorker 需要 Workerman\\Timer，请在 webman 进程内启动');
        }
        $config = $this->config();
        \Workerman\Timer::add(
            (float) $config->pollInterval,
            function () use ($config): void {
                $this->tick($config->maxBatch);
            }
        );
    }

    /** graceful reload/stop：先停认领新任务；当前 tick 是同步执行，信号处理天然等它收尾。 */
    public function onWorkerReload(object $worker): void
    {
        $this->drain('reload');
    }

    public function onWorkerStop(object $worker): void
    {
        $this->drain('stop');
    }

    private function tick(int $maxBatch): void
    {
        if ($this->draining) {
            return;
        }
        try {
            $now = microtime(true);
            if ($now < $this->runtimeRetryAt) {
                return;
            }
            try {
                $runtime = TaskRuntime::requireWebman();
                $this->runtimeFailure = null;
            } catch (\Throwable $runtimeError) {
                // 数据库断电时任务进程保持存活并低频重试；错误签名变化才再次写日志，避免每秒刷爆日志。
                $signature = $runtimeError::class . ': ' . $runtimeError->getMessage();
                if ($signature !== $this->runtimeFailure) {
                    error_log('task 运行时暂不可用 ' . $signature);
                    $this->runtimeFailure = $signature;
                }
                $this->runtimeRetryAt = $now + 10.0;

                return;
            }
            for ($index = 0; $index < $maxBatch; $index++) {
                if ($runtime->executor->tick() === null) {
                    break;
                }
            }
        } catch (\Throwable $exception) {
            // 连接可能已断开：下个周期重建运行时，ProcessDatabase 负责探活重连
            error_log('task_worker tick 异常 ' . $exception::class . ': ' . $exception->getMessage());
        }
    }

    private function drain(string $reason): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        $error = null;
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->assertNoTransaction();
            $database?->close();
        } catch (\Throwable $caught) {
            $error = $caught::class;
        }
        $fields = ['reason' => $reason, 'database' => 'closed'];
        if ($error !== null) {
            $fields['error'] = $error;
        }
        $this->event('task_worker_drain', $fields);
    }

    /** @param array<string, scalar> $fields */
    private function event(string $event, array $fields = []): void
    {
        $pid = getmypid();
        $payload = ['event' => $event, 'pid' => is_int($pid) ? $pid : 0, 'time' => gmdate('c')] + $fields;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (class_exists(\Workerman\Worker::class)) {
            \Workerman\Worker::log(is_string($json) ? $json : '{"event":"task_worker_log_error"}');
            return;
        }
        error_log(is_string($json) ? $json : '{"event":"task_worker_log_error"}');
    }

    private function config(): TaskConfig
    {
        $raw = function_exists('config') ? config('plugin.sandadmin.task') : null;

        return TaskConfig::fromArray(is_array($raw) ? $raw : []);
    }
}
