<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

enum PluginLifecycleAction: string
{
    case Install = 'install';
    case Enable = 'enable';
    case Disable = 'disable';
    case Upgrade = 'upgrade';
    case Uninstall = 'uninstall';
}
