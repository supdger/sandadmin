<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 生命周期账本接口。实现方必须按 orgKey + app 隔离；读不到行时
 * 由调用方按 uninstalled 初始态处理，不能用缺失掩盖组织串线。
 */
interface PluginLifecycleStore
{
    /**
     * 同一 orgKey + app 的生命周期互斥锁。生产实现必须用数据库锁/等价
     * 互斥跨 Workerman 进程生效；内存实现只适用于单进程测试。
     */
    public function acquire(string $orgKey, string $app): void;

    public function release(string $orgKey, string $app): void;

    public function find(string $orgKey, string $app): ?PluginLifecycleRecord;

    /** @return list<PluginLifecycleRecord> */
    public function listByState(PluginLifecycleState $state): array;

    public function save(PluginLifecycleRecord $record): void;

    public function delete(string $orgKey, string $app): void;
}
