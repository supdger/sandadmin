<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Task;

/** 宿主任务定义里的插件主体绑定；处理器自身不得自报插件名。 */
interface PluginTaskBindingProvider
{
    public function pluginCodeForType(string $type): ?string;
}
