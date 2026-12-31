<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/** 需要操作级二次验证（sudo）的高危插件生命周期动作。 */
enum SudoOperation: string
{
    case PluginInstall = 'plugin_install';
    case PluginUpgrade = 'plugin_upgrade';
    case PluginEnable = 'plugin_enable';
    case PluginDisable = 'plugin_disable';
    case PluginUninstall = 'plugin_uninstall';

    /** 是否在生产编译态受控开放（仅启停开放，安装/升级/卸载在生产编译态返回 404）。 */
    public function allowedInCompiled(): bool
    {
        return $this === self::PluginEnable || $this === self::PluginDisable;
    }
}
