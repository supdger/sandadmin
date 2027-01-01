<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件登记账本：sand_system_plugin 表的读写口。安装闸查已装版本
 * 与依赖，生命周期收尾写状态；持久状态使用七态模型；Expand 版本内启用态仍写 installed 以兼容上一版制品。
 * 生命周期执行器需要的状态迁移、租约核验与对象所有权见 LifecycleRegistry。
 */
interface PluginRegistry
{
    /** 插件实体仍存在（含停用、升级中、损坏）返回版本号，未装或已卸载返回 null。 */
    public function installedVersion(string $app): ?string;

    /** 仅启用态（enabled，或 Expand 版本写入的 installed）返回版本号；执行准入与依赖运行面使用。 */
    public function enabledVersion(string $app): ?string;

    /** 是否允许插件 HTTP、文件、任务等执行入口继续运行。 */
    public function isExecutable(string $app): bool;

    /**
     * 全部已装插件的版本表，requires 依赖检查用。
     * @return array<string, string>
     */
    public function installedVersions(): array;

    /**
     * 已安装及已卸载但仍保留账本/数据的插件标识全集；命名与表前缀保护用。
     * @return list<string>
     */
    public function occupiedApps(): array;

    /** 升级动作动文件前把稳定态切到 upgrading；前提不满足或写入失败必须抛出，调用方不得继续动文件。 */
    public function beginUpgrade(string $app, PluginSnapshot $snapshot): void;

    /** 迁移、登记与契约产物一致后按快照恢复升级前状态；已结案或遗留旧日志可幂等通过。 */
    public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void;

    /**
     * 首装与卸载后重装在受控安装闭环完成后保持 disabled，必须独立启用；
     * 已装插件升级只换版本与清单摘要，不在这里恢复 upgrading。
     */
    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void;

    /** 只放行 disabled；其余状态或与预期代次不一致时不变。 */
    public function recordEnable(string $app, ?int $expectedStateVersion = null): void;

    /** 只停用 enabled；其余状态不变。 */
    public function recordDisable(string $app): void;

    /** purge 为真删行，否则置 uninstalled 保留行（数据处理口径是 keep 的账本对应）。 */
    public function recordUninstall(string $app, bool $purge): void;

    /** 当前账本行；从未登记返回 null。 */
    public function snapshot(string $app): ?PluginSnapshot;

    /** 动作失败后按快照写回，包括启停状态；行已不存在时不新建。提供预期代次时拒绝覆盖已变化的行。 */
    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void;
}
