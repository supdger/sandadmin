<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/** 插件生命周期五态；upgrading 是升级事务中的受控暂态。 */
enum PluginLifecycleState: string
{
    case Installed = 'installed';
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    case Upgrading = 'upgrading';
    case Uninstalled = 'uninstalled';
}
