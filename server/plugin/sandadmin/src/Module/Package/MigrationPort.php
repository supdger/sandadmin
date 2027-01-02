<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * N02 多命名空间迁移器端口：由唯一执行器在 L3 迁移锁保护下调用。
 * 连接丢失即中止，禁止自动重连继续下一条 SQL；返回结构化回执供 PackageJournal 落盘。
 */
interface MigrationPort
{
    /** 在目标库固定物理会话上获取 L3 迁移锁；锁被占用时抛 LifecycleException(PLUGIN_BUSY)。 */
    public function acquireLock(string $connectionName): void;

    /** 释放目标库 L3 迁移锁。 */
    public function releaseLock(string $connectionName): void;

    /**
     * 在 L3 迁移锁内执行插件多命名空间迁移并返回回执（含实际创建对象所有权清单）。
     *
     * @param array<string, mixed> $context
     */
    public function migrate(
        string $app,
        string $namespace,
        string $pluginPath,
        string $driver,
        array $context = [],
    ): MigrationReceipt;

    /**
     * 恢复或离线清理前的现场结构核验：检查目标库中是否存在未确认残留或对象状态漂移。
     *
     * @param list<OwnershipRecord> $entries
     * @return array{verified: bool, unconfirmed: bool, missing: list<string>, problems: list<string>}
     */
    public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array;

    /**
     * 离线受控清理逐对象物理删除（严禁按前缀推导删表、严禁执行插件卸载 PHP）。
     */
    public function dropOwnedObject(OwnershipRecord $entry): bool;
}
