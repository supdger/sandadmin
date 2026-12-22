<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/**
 * 插件运行状态与执行资格统一判定契约（controlled_service）。
 * 强制区分已安装版本、当前可运行版本与执行资格，严禁用 installedVersion() 代替执行资格判定。
 */
interface PluginRuntimeStatusInterface
{
    /** 已安装版本（含 enabled/disabled 等已装态，兼容历史 installed）；未装或已卸载返回 null。 */
    public function installedVersion(string $pluginCode): ?string;

    /** 当前可运行版本（仅 enabled / 历史兼容 installed 返回版本号，disabled 或其他态返回 null）。 */
    public function enabledVersion(string $pluginCode): ?string;

    /** 当前执行资格（权威实时判定；停用、未安装、异常或状态未知一律返回 false，fail-closed）。 */
    public function isExecutable(string $pluginCode): bool;

    /** 单个插件的状态版本号（停用/启用/升级时单调递增；未装或未知返回 0）。 */
    public function stateVersion(string $pluginCode): int;

    /** 全局插件状态版本号（供运行时清单刷新与缓存失效判断）。 */
    public function globalStateVersion(): int;

    /** 当前权威运行态快照；未知、未安装或存储异常返回 null（fail-closed）。 */
    public function runtimeSnapshot(string $pluginCode): ?PluginRuntimeSnapshot;
}
