<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件包迁移执行口。安装闸先 preflight fail-closed，文件落位后、扩展注册前执行；
 * 具体实现必须复用内核统一迁移执行器，不允许插件包自执行 SQL。
 */
interface PluginMigrationExecutor
{
    /** @return list<string> */
    public function preflight(PluginPackageManifest $manifest): array;

    /** @param string $payloadRoot 解包后的插件载荷根目录 */
    public function apply(PluginPackageManifest $manifest, string $payloadRoot): void;

    /**
     * 目标库里本命名空间的迁移事实：已应用版本，以及是否有未结案的迁移意图。
     * 读不出来必须抛出，不能当作没改过。
     *
     * @return array{applied: list<string>, open: bool}
     */
    public function ledgerState(string $namespace): array;
}
