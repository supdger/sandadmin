<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 升级中断现场的文件/安装账本对齐口。实现方在生命周期锁内执行；
 * 无法判断或修正失败必须抛异常，不能把不确定现场交给账本收尾。
 */
interface PluginUpgradeReconciler
{
    public function reconcile(PluginLifecycleRecord $record): UpgradeRecoveryResult;
}
