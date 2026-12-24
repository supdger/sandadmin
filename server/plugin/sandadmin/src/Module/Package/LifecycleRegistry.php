<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件 7 态持久注册表与对象所有权契约（扩展 PluginRegistry 保持向后兼容）。
 * 显式区分 installedVersion() / enabledVersion() / isExecutable()，满足 P0-06 0 延迟停用底线。
 */
interface LifecycleRegistry extends PluginRegistry
{
    /** 当前处于 enabled 状态的可运行版本号，停用或未装返回 null。 */
    public function enabledVersion(string $app): ?string;

    /** 当前权威执行资格（停用事务提交后立刻返回 false，严禁依赖过期缓存放行）。 */
    public function isExecutable(string $app): bool;

    /** 读取完整插件记录（含 uninstalled/broken 等全部 7 态）。 */
    public function pluginRecord(string $app): ?PluginRecord;

    /**
     * 列出全部插件记录（含已卸载保留数据的记录，用于词干冲突与状态对账）。
     *
     * @return list<PluginRecord>
     */
    public function allRecords(): array;

    /** 写入或更新完整插件记录并递增 state_version。 */
    public function saveRecord(PluginRecord $record, ?LifecycleLease $lease = null, ?int $expectedStateVersion = null, ?PluginState $expectedState = null): PluginRecord;

    /**
     * 执行受控状态迁移并递增 state_version；非法状态跳转抛 LifecycleException。
     *
     * @param array<string, mixed> $patch
     */
    public function transitionState(string $app, PluginState $target, array $patch = [], ?LifecycleLease $lease = null): PluginRecord;

    /**
     * 登记经验证迁移实际创建的数据库对象所有权；若唯一键已被其他插件占用则拒绝。
     *
     * @param list<OwnershipRecord> $entries
     */
    public function recordOwnership(string $app, array $entries, ?LifecycleLease $lease = null): void;

    /**
     * 查询某插件登记的全部数据库对象所有权。
     *
     * @return list<OwnershipRecord>
     */
    public function ownedObjects(string $app): array;

    /** 批量更新插件所有权状态（active / retained / purged）。 */
    public function markObjectsState(string $app, string $ownershipState, ?LifecycleLease $lease = null): void;

    /** 仅限离线受控清理验证通过后归档清理登记（严禁普通卸载调用）。 */
    public function purgePlugin(string $app, ?LifecycleLease $lease = null): void;
}
