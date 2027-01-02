<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PluginRuntimeProbe;
use Sandadmin\Module\Package\PluginRuntimeState;

/** 对所有插件给出同一运行状态，免去在磁盘上铺插件目录。 */
final readonly class FakeRuntimeProbe implements PluginRuntimeProbe
{
    public function __construct(private PluginRuntimeState $state = PluginRuntimeState::Ready)
    {
    }

    public function runtimeState(string $app): PluginRuntimeState
    {
        return $this->state;
    }
}
