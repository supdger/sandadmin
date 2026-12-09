<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Plugin\Lifecycle;

use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStore;

/**
 * 进程内存版生命周期账本：供单元测试与嵌入方契约验证使用。
 * 它不跨 Workerman 进程共享，生产实现必须接共享持久存储。
 */
final class MemoryStateStore implements PluginLifecycleStore
{
    /** @var array<string, array<string, PluginLifecycleRecord>> */
    private array $records = [];

    public function acquire(string $orgKey, string $app): void
    {
    }

    public function release(string $orgKey, string $app): void
    {
    }

    public function find(string $orgKey, string $app): ?PluginLifecycleRecord
    {
        return $this->records[$orgKey][$app] ?? null;
    }

    /** @return list<PluginLifecycleRecord> */
    public function listByState(PluginLifecycleState $state): array
    {
        $records = [];
        foreach ($this->records as $apps) {
            foreach ($apps as $record) {
                if ($record->state === $state) {
                    $records[] = $record;
                }
            }
        }

        return $records;
    }

    public function save(PluginLifecycleRecord $record): void
    {
        if (!isset($this->records[$record->orgKey])) {
            $this->records[$record->orgKey] = [];
        }
        $this->records[$record->orgKey][$record->app] = $record;
    }

    public function delete(string $orgKey, string $app): void
    {
        unset($this->records[$orgKey][$app]);
        if (($this->records[$orgKey] ?? []) === []) {
            unset($this->records[$orgKey]);
        }
    }
}
