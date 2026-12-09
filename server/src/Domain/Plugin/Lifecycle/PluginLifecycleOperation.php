<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 生命周期状态变更包裹的实际操作。run 失败时框架先调 rollback，
 * 再恢复账本；rollback 抛错不会吞掉原始失败，但会进异常的问题清单。
 */
interface PluginLifecycleOperation
{
    public function run(PluginLifecycleEvent $event): void;

    public function rollback(PluginLifecycleEvent $event, \Throwable $failure): void;

    /** 后置钩子全部通过后收尾；实现必须幂等，清理失败不得改变已成功的状态。 */
    public function commit(PluginLifecycleEvent $event): void;
}
