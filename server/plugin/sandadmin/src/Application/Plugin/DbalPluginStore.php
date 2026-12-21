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

    public function __construct(private readonly Connection $connection)
    {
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
        $stateVersion = is_numeric($row['state_version'] ?? null) ? max(0, (int) $row['state_version']) : 1;

        return new PluginRuntimeSnapshot($code, $state, $version, $stateVersion);
    }

    public function globalStateVersion(): int
    {
        if ($this->supportsStateVersion()) {
            $value = $this->connection->fetchOne('SELECT COALESCE(SUM(state_version), 0) FROM sand_system_plugin');

            return is_numeric($value) ? max(0, (int) $value) : 0;
        }
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_plugin');

        return is_numeric($count) ? max(0, (int) $count) : 0;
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
