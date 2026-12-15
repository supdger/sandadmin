<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

/**
 * 运行依赖延迟装配的任务处理器：工厂对象可在连接注册表启动期冻结，
 * 真实处理器到首次执行时才按当前进程连接构建。
 */
final class DeferredTaskHandler implements TaskHandler
{
    /** @var \Closure(): TaskHandler */
    private readonly \Closure $factory;

    private ?TaskHandler $inner = null;

    /** @param callable(): TaskHandler $factory */
    public function __construct(callable $factory)
    {
        $this->factory = $factory(...);
    }

    public function handle(TaskRun $task, TaskProgress $progress): ?array
    {
        $inner = $this->inner;
        if (!$inner instanceof TaskHandler) {
            $inner = ($this->factory)();
            $this->inner = $inner;
        }

        return $inner->handle($task, $progress);
    }
}
