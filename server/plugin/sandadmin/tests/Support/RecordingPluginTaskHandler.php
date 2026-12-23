<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Task\PluginTaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;

final class RecordingPluginTaskHandler implements PluginTaskHandler
{
    public function handle(TaskRun $task, TaskProgress $progress): ?array
    {
        throw new \LogicException('plugin task must run through the plugin execution scope');
    }

    public function handleForPlugin(TaskRun $task, TaskProgress $progress, PluginConnectionIdentity $identity): array
    {
        return ['plugin' => $identity->code()];
    }
}
