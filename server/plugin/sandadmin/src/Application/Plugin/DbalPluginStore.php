<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginStateStoreInterface;

/**
 * 基于宿主权威库 sand_system_plugin 的插件状态存储。
 * 兼容 1.0 基线表结构（code/version/state）与 N01 扩展后的 state_version 列。
 */
final class DbalPluginStore implements PluginStateStoreInterface
{
    private ?bool $hasVersionColumn = null;

    private readonly PluginRuntimeStateWriter $stateWriter;

    public function __construct(private readonly Connection $connection)
    {
        $this->stateWriter = new PluginRuntimeStateWriter($connection);
    }

    public function snapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        if ($this->supportsStateVersion()) {
            $row = $this->connection->fetchAssociative(
                'SELECT code, state, version, state_version FROM sand_system_plugin WHERE code = :code',
                ['code' => $pluginCode],
            );
        } else {
            $row = $this->connection->fetchAssociative(
                'SELECT code, state, version FROM sand_system_plugin WHERE code = :code',
                ['code' => $pluginCode],
            );
        }
        if ($row === false) {
            return null;
        }
        $code = is_string($row['code'] ?? null) ? $row['code'] : $pluginCode;
        $state = is_string($row['state'] ?? null) ? $row['state'] : 'uninstalled';
        $version = is_string($row['version'] ?? null) && $row['version'] !== '' ? $row['version'] : null;
        $stateVersion = is_numeric($row['state_version'] ?? null) ? max(0, (int) $row['state_version']) : 0;

        return new PluginRuntimeSnapshot($code, $state, $version, $stateVersion, $this->stateWriter->currentAssemblyRelease());
    }

    public function globalStateVersion(): int
    {
        // 只有单行计数器在状态事务内原子推进的值才是持久单调全局代次；
        // 老库的 COUNT/SUM 或事件自增号会受删除、重装与提交顺序影响，不能充当缓存新鲜证明。
        return $this->stateWriter->globalStateVersion() ?? 0;
    }

    private function supportsStateVersion(): bool
    {
        if ($this->hasVersionColumn !== null) {
            return $this->hasVersionColumn;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_plugin');
            $this->hasVersionColumn = array_key_exists('state_version', $columns);
        } catch (\Throwable) {
            $this->hasVersionColumn = false;
        }

        return $this->hasVersionColumn;
    }
}
