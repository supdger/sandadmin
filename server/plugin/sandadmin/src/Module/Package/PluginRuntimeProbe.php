<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/** 判断已启用插件在本进程里能否执行；依赖磁盘文件与装配代次，由宿主实现。 */
interface PluginRuntimeProbe
{
    public function runtimeState(string $app): PluginRuntimeState;
}
