<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件登记账本：sand_system_plugin 表的读写口。安装闸查已装版本
 * 与依赖，生命周期收尾写状态；持久状态使用七态模型，禁止再写旧 installed 值。
 */
interface PluginRegistry
{
    /** 插件实体仍存在（含停用、升级中、损坏）返回版本号，未装或已卸载返回 null。 */
    public function installedVersion(string $app): ?string;

    /** 仅 enabled 状态返回版本号；执行准入与依赖运行面使用。 */
    public function enabledVersion(string $app): ?string;

    /** 是否允许插件 HTTP、文件、任务等执行入口继续运行。 */
    public function isExecutable(string $app): bool;

    /**
     * 全部已装插件的版本表，requires 依赖检查用。
     * @return array<string, string>
     */
    public function installedVersions(): array;

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void;

    public function recordEnable(string $app): void;

    public function recordDisable(string $app): void;

    /** purge 为真删行，否则置 uninstalled 保留行（数据处理口径是 keep 的账本对应）。 */
    public function recordUninstall(string $app, bool $purge): void;
}
