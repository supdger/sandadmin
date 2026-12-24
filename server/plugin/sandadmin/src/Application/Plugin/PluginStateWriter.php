<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * 插件状态版本与装配代次写入器。
 * 所有 state_version、全局单调版本和状态事件都必须与插件状态写在同一个数据库事务里；
 * 老库缺 N08 列/事件表/运行态指针表时静默退化为无持久版本（读取侧会拒绝使用缓存证明）。
 */
final class PluginStateWriter
{
    private ?bool $hasStateVersion = null;

    private ?bool $hasEventTable = null;

    private ?bool $hasStateTable = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    /** 在状态事务内推进单个插件版本、全局单调版本，并追加状态事件。 */
    public function advanceState(string $pluginCode, string $releaseId = ''): void
    {
        $stateVersion = 0;
        if ($this->supportsRuntimeStateTable()) {
            $this->ensureRuntimeStateRow();
            // 单行计数器在同一事务内递增并加行锁；与事件号不同，提交顺序不会让已缓存版本被误判新鲜。
            $this->connection->executeStatement(
                'UPDATE sand_system_plugin_runtime_state'
                . ' SET global_state_version = global_state_version + 1, update_time = CURRENT_TIMESTAMP WHERE id = 1',
            );
        }
        if ($this->supportsStateVersion()) {
            // 先给插件行加写锁，再读事件账本；否则两个并发状态事务可能读到同一个最大版本。
            $this->connection->executeStatement(
                'UPDATE sand_system_plugin SET state_version = COALESCE(state_version, 0) WHERE code = :code',
                ['code' => $pluginCode],
            );
            $current = 0;
            $value = $this->connection->fetchOne(
                'SELECT state_version FROM sand_system_plugin WHERE code = :code',
                ['code' => $pluginCode],
            );
            if (is_numeric($value)) {
                $current = max(0, (int) $value);
            }
            if ($this->supportsEventTable()) {
                // 事件账本跨 purge/reinstall 保留插件世代；下一版取账本与行内版本的较大者，
                // 防止物理删行后新行从低版本重新开始，误放行旧流式身份。
                $persisted = $this->connection->fetchOne(
                    'SELECT COALESCE(MAX(state_version), 0) FROM sand_system_plugin_state_event'
                    . " WHERE event_type = 'state' AND plugin_code = :code",
                    ['code' => $pluginCode],
                );
                if (is_numeric($persisted)) {
                    $current = max($current, (int) $persisted);
                }
            }
            $stateVersion = $current + 1;
            $this->connection->executeStatement(
                'UPDATE sand_system_plugin SET state_version = :version WHERE code = :code',
                ['version' => $stateVersion, 'code' => $pluginCode],
            );
        }
        if ($this->supportsEventTable()) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_plugin_state_event (event_type, plugin_code, state_version, release_id)'
                . " VALUES ('state', :code, :version, :release)",
                ['code' => $pluginCode, 'version' => $stateVersion, 'release' => $releaseId],
            );
        }
    }

    /**
     * 用 expected_previous_release_id 原子切换活动装配指针；同代次重复发布幂等。
     * 并发同代次发布只有一个事务获胜，另一方重读到同代次后按幂等成功处理。
     */
    public function publishAssemblyRelease(string $releaseId, ?string $requiredPrevious = null): void
    {
        if ($releaseId === '' || !$this->supportsRuntimeStateTable()) {
            return;
        }
        if ($this->currentAssemblyRelease() === $releaseId) {
            return;
        }
        try {
            $this->connection->transactional(function () use ($releaseId, $requiredPrevious): void {
                $this->ensureRuntimeStateRow();
                $expected = $requiredPrevious ?? $this->currentAssemblyRelease();
                if ($expected === $releaseId) {
                    return;
                }
                $affected = $this->connection->executeStatement(
                    'UPDATE sand_system_plugin_runtime_state SET'
                    . ' previous_assembly_release_id = assembly_release_id,'
                    . ' assembly_release_id = :release,'
                    . ' global_state_version = global_state_version + 1,'
                    . ' update_time = CURRENT_TIMESTAMP'
                    . ' WHERE id = 1 AND assembly_release_id = :expected',
                    ['release' => $releaseId, 'expected' => $expected],
                );
                if ($affected !== 1) {
                    throw new \RuntimeException('assembly release activation conflict');
                }
                if ($this->supportsEventTable()) {
                    $this->connection->executeStatement(
                        'INSERT INTO sand_system_plugin_state_event (event_type, plugin_code, state_version, release_id)'
                        . ' VALUES (\'assembly\', NULL, 0, :release)',
                        ['release' => $releaseId],
                    );
                }
            });
        } catch (\Throwable $error) {
            if ($this->currentAssemblyRelease() !== $releaseId) {
                throw $error;
            }
        }
    }

    /**
     * 存量升级后的首次发布：只在活动代次仍是迁移初值（空串）时写入，绝不覆盖已发布代次。
     * 返回本次是否完成了首次发布。
     */
    public function initializeAssemblyRelease(string $releaseId): bool
    {
        if ($releaseId === '' || !$this->supportsRuntimeStateTable() || $this->currentAssemblyRelease() !== '') {
            return false;
        }
        // 期望旧值固定为空串：与生命周期发布并发时条件更新落空，不会回盖新代次。
        try {
            $this->publishAssemblyRelease($releaseId, '');
        } catch (\RuntimeException $error) {
            if ($this->currentAssemblyRelease() === '') {
                throw $error;
            }

            return false;
        }

        return true;
    }

    /** @phpstan-impure */
    public function currentAssemblyRelease(): string
    {
        if ($this->supportsRuntimeStateTable()) {
            $value = $this->connection->fetchOne(
                'SELECT assembly_release_id FROM sand_system_plugin_runtime_state WHERE id = 1',
            );

            return is_string($value) ? $value : '';
        }
        if (!$this->supportsEventTable()) {
            return '';
        }
        // 0045 前的滚动升级窗口只读旧事件账本；0045 就绪后单行指针是唯一权威。
        $value = $this->connection->fetchOne(
            'SELECT release_id FROM sand_system_plugin_state_event'
            . ' WHERE event_type = \'assembly\' ORDER BY id DESC LIMIT 1',
        );

        return is_string($value) ? $value : '';
    }

    public function globalStateVersion(): ?int
    {
        if (!$this->supportsRuntimeStateTable()) {
            return null;
        }
        $value = $this->connection->fetchOne(
            'SELECT global_state_version FROM sand_system_plugin_runtime_state WHERE id = 1',
        );

        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    private function ensureRuntimeStateRow(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_plugin_runtime_state (id) VALUES (1) ON CONFLICT (id) DO NOTHING',
            );

            return;
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('INSERT IGNORE INTO sand_system_plugin_runtime_state (id) VALUES (1)');

            return;
        }
        if ($platform instanceof SQLitePlatform) {
            $this->connection->executeStatement('INSERT OR IGNORE INTO sand_system_plugin_runtime_state (id) VALUES (1)');

            return;
        }

        throw new \RuntimeException('unsupported database platform for plugin runtime state');
    }

    private function supportsStateVersion(): bool
    {
        if ($this->hasStateVersion !== null) {
            return $this->hasStateVersion;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_plugin');
            $this->hasStateVersion = array_key_exists('state_version', $columns);
        } catch (\Throwable) {
            $this->hasStateVersion = false;
        }

        return $this->hasStateVersion;
    }

    private function supportsEventTable(): bool
    {
        if ($this->hasEventTable !== null) {
            return $this->hasEventTable;
        }
        try {
            $this->hasEventTable = $this->connection->createSchemaManager()->tablesExist(['sand_system_plugin_state_event']);
        } catch (\Throwable) {
            $this->hasEventTable = false;
        }

        return $this->hasEventTable;
    }

    private function supportsRuntimeStateTable(): bool
    {
        if ($this->hasStateTable !== null) {
            return $this->hasStateTable;
        }
        try {
            $this->hasStateTable = $this->connection->createSchemaManager()->tablesExist(['sand_system_plugin_runtime_state']);
        } catch (\Throwable) {
            $this->hasStateTable = false;
        }

        return $this->hasStateTable;
    }
}
