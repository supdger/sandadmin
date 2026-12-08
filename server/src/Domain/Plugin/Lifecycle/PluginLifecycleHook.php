<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 生命周期钩子契约。handle 抛异常表示拒绝或执行失败；rollback 必须
 * 幂等，即使对应 handle 没完整执行，也不得依赖插件私有全局状态。
 */
interface PluginLifecycleHook
{
    public function handle(PluginLifecycleEvent $event): void;

    public function rollback(PluginLifecycleEvent $event): void;
}
