<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 已成功执行、但后置钩子失败的包动作补偿口。调用方先恢复插件目录，
 * 实现方再把登记账本与契约生成物收回同一版本；version 为 null 表示回滚全新安装。
 */
interface PluginPackageRollback
{
    public function rollbackSuccessfulAction(string $app, ?string $version): void;
}
