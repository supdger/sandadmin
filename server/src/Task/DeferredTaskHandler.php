<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

/**
 * 运行依赖延迟装配的任务处理器：工厂对象可在连接注册表启动期冻结，
 * 每次执行任务都重新按当前上下文取连接并构建真实处理器，避免常驻内存
 * 把已失效的 PDO 一起留住。
 */
final class DeferredTaskHandler implements TaskHandler
{
    /** @var \Closure(): TaskHandler */
    private readonly \Closure $factory;

    /** @param \Closure(): TaskHandler $factory */
    public function __construct(\Closure $factory)
    {
        $this->factory = $factory;
    }

    public function handle(TaskRun $task, TaskProgress $progress): ?array
    {
        return ($this->factory)()->handle($task, $progress);
    }
}
