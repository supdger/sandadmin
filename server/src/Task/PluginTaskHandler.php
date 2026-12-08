<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Task;

use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;

/**
 * 插件任务处理器契约：由宿主 TaskExecutor 按插件主体签发并注入连接身份，
 * 任务结束或异常时立即吊销，禁止插件自行构造连接身份。
 */
interface PluginTaskHandler extends TaskHandler
{
    public function pluginCode(): string;

    /**
     * @return array<string, mixed>|null JSON 可编码的结果摘要，写入 result 列
     */
    public function handleForPlugin(TaskRun $task, TaskProgress $progress, PluginConnectionIdentity $plugin): ?array;
}
