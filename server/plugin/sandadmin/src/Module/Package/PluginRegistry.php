<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件登记账本基础接口：sand_system_plugin 表的读写口。
 * 完整 7 态生命周期状态机、0 延迟执行资格判定与对象所有权登记见 LifecycleRegistry。
 */
interface PluginRegistry
{
    /** 当前权威执行资格：只有已启用插件为 true，停用、过渡态与损坏一律 false。 */
    public function isExecutable(string $app): bool;

    /** 已装返回版本号，未装或已卸载返回 null。 */
    public function installedVersion(string $app): ?string;

    /**
     * 全部已装插件的版本表，requires 依赖检查用。
     * @return array<string, string>
     */
    public function installedVersions(): array;

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void;

    /** purge 为真删行，否则置 uninstalled 保留行（数据处理口径是 keep 的账本对应）。 */
    public function recordUninstall(string $app, bool $purge): void;
}
