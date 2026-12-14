<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleOperation;

/** 纯状态切换（如启用/停用）使用的空操作；回滚同样无副作用。 */
final class EmptyLifecycleOperation implements PluginLifecycleOperation
{
    public function run(PluginLifecycleEvent $event): void
    {
    }

    public function rollback(PluginLifecycleEvent $event, \Throwable $failure): void
    {
    }

    public function commit(PluginLifecycleEvent $event): void
    {
    }
}
