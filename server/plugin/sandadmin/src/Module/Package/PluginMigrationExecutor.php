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

    /**
     * @param string $payloadRoot 解包或恢复材料物化后的插件载荷根目录
     * @param ?string $expectedTarget 迁移前记录的目标摘要；执行前须在迁移锁内复核
     *
     * 只有能证明意图账本与业务结构都未写入时，实现才允许抛
     * MigrationNotStartedException；其他失败一律按可能已动库保守恢复。
     */
    public function apply(PluginPackageManifest $manifest, string $payloadRoot, ?string $expectedTarget = null): void;

    /**
     * 在迁移锁内读取物理目标摘要、已应用版本及未结案意图。恢复时须在释放锁前
     * 同步调用 $inspect，账本缺失或状态不明则抛出，不执行回调。
     *
     * @param (\Closure(array{applied: list<string>, open: bool, target: string}): void)|null $inspect
     * @return array{applied: list<string>, open: bool, target: string}
     */
    public function ledgerState(string $namespace, ?\Closure $inspect = null): array;
}
