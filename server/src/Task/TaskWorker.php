<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\ConnectionRegistry;
use Sandadmin\Infra\Db\DatabaseUse;
use Sandadmin\Infra\Db\ProcessDatabase;

/**
 * 任务 worker：webman 自定义进程入口，周期性认领并执行任务。
 * 不创建表结构——sand_system_task_run 由基线迁移负责。
 */
final class TaskWorker
{
    public function onWorkerStart(object $worker): void
    {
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

    private function tick(int $maxBatch): void
    {
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->beginUse();
            $registry = ConnectionRegistry::fromWebman();
            $use = $registry instanceof ConnectionRegistry ? $registry->beginUse() : DatabaseUse::begin(null);
            try {
                $runtime = TaskRuntime::fromWebman();
                if ($runtime === null) {
                    return;
                }
                for ($index = 0; $index < $maxBatch; $index++) {
                    if ($runtime->executor->tick() === null) {
                        break;
                    }
                }
                $database?->assertNoTransaction();
            } finally {
                $use->close();
            }
        } catch (\Throwable $exception) {
            // 连接可能已断开：下个周期重建运行时，ProcessDatabase 负责探活重连
            error_log('task_worker tick 异常 ' . $exception::class . ': ' . $exception->getMessage());
        }
    }

    private function config(): TaskConfig
    {
        $raw = function_exists('config') ? config('task') : null;

        return TaskConfig::fromArray(is_array($raw) ? $raw : []);
    }
}
