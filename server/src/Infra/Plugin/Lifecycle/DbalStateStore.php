<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Plugin\Lifecycle;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStore;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * sand_system_plugin_lifecycle 的 DBAL 账本。PostgreSQL 用 advisory lock、
 * MySQL 用命名锁串行同一 org_key + plugin_code 的生命周期；锁随连接断开自动释放，
 * 不依赖 Workerman 进程内存保存状态。
 */
final class DbalStateStore implements PluginLifecycleStore
{
    private readonly SqlDialect $dialect;

    public function __construct(private readonly Connection $connection)
    {
        $this->dialect = SqlDialect::fromConnection($connection);
    }

    public function acquire(string $orgKey, string $app): void
    {
        if ($this->dialect->isMysql()) {
            $acquired = $this->connection->fetchOne('SELECT GET_LOCK(?, 0)', [$this->lockName($orgKey, $app)]);
        } else {
            $acquired = $this->connection->fetchOne('SELECT pg_try_advisory_lock(?)', [$this->lockKey($orgKey, $app)]);
        }
        if (!$this->lockTruthy($acquired)) {
            throw new PluginLifecycleException('插件生命周期锁获取失败', [
                '插件 ' . $app . ' 在组织 ' . $orgKey . ' 已有生命周期操作进行中',
            ]);
        }
    }

    public function release(string $orgKey, string $app): void
    {
        if ($this->dialect->isMysql()) {
            $released = $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$this->lockName($orgKey, $app)]);
        } else {
            $released = $this->connection->fetchOne('SELECT pg_advisory_unlock(?)', [$this->lockKey($orgKey, $app)]);
        }
        if (!$this->lockTruthy($released)) {
            throw new \RuntimeException('插件生命周期锁释放失败：' . $orgKey . '/' . $app);
        }
    }

    public function find(string $orgKey, string $app): ?PluginLifecycleRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT state, version, target_version, rollback_state, rollback_version'
            . ' FROM sand_system_plugin_lifecycle WHERE org_key = ? AND plugin_code = ?',
            [$orgKey, $app],
        );
        if ($row === false) {
            return null;
        }
        $state = is_string($row['state'] ?? null) ? PluginLifecycleState::tryFrom((string) $row['state']) : null;
        if (!$state instanceof PluginLifecycleState) {
            throw new \RuntimeException('插件生命周期账本含未知状态：' . $orgKey . '/' . $app);
        }
        $rollbackState = null;
        $rawRollbackState = $row['rollback_state'] ?? null;
        if (is_string($rawRollbackState)) {
            $rollbackState = PluginLifecycleState::tryFrom($rawRollbackState);
            if (!$rollbackState instanceof PluginLifecycleState) {
                throw new \RuntimeException('插件生命周期账本含未知回滚状态：' . $orgKey . '/' . $app);
            }
        }

        return new PluginLifecycleRecord(
            $orgKey,
            $app,
            $state,
            $this->nullableString($row['version'] ?? null),
            $this->nullableString($row['target_version'] ?? null),
            $rollbackState,
            $this->nullableString($row['rollback_version'] ?? null),
        );
    }

    /** @return list<PluginLifecycleRecord> */
    public function listByState(PluginLifecycleState $state): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT org_key, plugin_code, state, version, target_version, rollback_state, rollback_version'
            . ' FROM sand_system_plugin_lifecycle WHERE state = ? ORDER BY org_key, plugin_code',
            [$state->value],
        );
        $records = [];
        foreach ($rows as $row) {
            $orgKey = $row['org_key'] ?? null;
            $app = $row['plugin_code'] ?? null;
            $rowState = is_string($row['state'] ?? null) ? PluginLifecycleState::tryFrom((string) $row['state']) : null;
            if (!is_string($orgKey) || !is_string($app) || !$rowState instanceof PluginLifecycleState) {
                throw new \RuntimeException('插件生命周期账本含不可恢复状态行');
            }
            $rollbackState = null;
            $rawRollbackState = $row['rollback_state'] ?? null;
            if (is_string($rawRollbackState)) {
                $rollbackState = PluginLifecycleState::tryFrom($rawRollbackState);
                if (!$rollbackState instanceof PluginLifecycleState) {
                    throw new \RuntimeException('插件生命周期账本含未知回滚状态：' . $orgKey . '/' . $app);
                }
            }
            $records[] = new PluginLifecycleRecord(
                $orgKey,
                $app,
                $rowState,
                $this->nullableString($row['version'] ?? null),
                $this->nullableString($row['target_version'] ?? null),
                $rollbackState,
                $this->nullableString($row['rollback_version'] ?? null),
            );
        }

        return $records;
    }

    public function save(PluginLifecycleRecord $record): void
    {
        $params = [
            'org_key' => $record->orgKey,
            'plugin_code' => $record->app,
            'state' => $record->state->value,
            'version' => $record->version,
            'target_version' => $record->targetVersion,
            'rollback_state' => $record->rollbackState?->value,
            'rollback_version' => $record->rollbackVersion,
        ];
        if ($this->dialect->isPostgresql()) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_plugin_lifecycle'
                . ' (org_key, plugin_code, state, version, target_version, rollback_state, rollback_version)'
                . ' VALUES (:org_key, :plugin_code, :state, :version, :target_version, :rollback_state, :rollback_version)'
                . ' ON CONFLICT (org_key, plugin_code) DO UPDATE SET'
                . ' state = EXCLUDED.state, version = EXCLUDED.version, target_version = EXCLUDED.target_version,'
                . ' rollback_state = EXCLUDED.rollback_state, rollback_version = EXCLUDED.rollback_version,'
                . ' update_time = CURRENT_TIMESTAMP',
                $params,
            );

            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_plugin_lifecycle'
            . ' (org_key, plugin_code, state, version, target_version, rollback_state, rollback_version)'
            . ' VALUES (:org_key, :plugin_code, :state, :version, :target_version, :rollback_state, :rollback_version)'
            . ' AS new ON DUPLICATE KEY UPDATE'
            . ' state = new.state, version = new.version, target_version = new.target_version,'
            . ' rollback_state = new.rollback_state, rollback_version = new.rollback_version,'
            . ' update_time = CURRENT_TIMESTAMP',
            $params,
        );
    }

    public function delete(string $orgKey, string $app): void
    {
        $this->connection->executeStatement(
            'DELETE FROM sand_system_plugin_lifecycle WHERE org_key = ? AND plugin_code = ?',
            [$orgKey, $app],
        );
    }

    private function lockName(string $orgKey, string $app): string
    {
        return 'sand-plugin-lifecycle-' . sha1($orgKey . "\0" . $app);
    }

    private function lockKey(string $orgKey, string $app): int
    {
        return intval(hexdec(substr(hash('sha256', $orgKey . "\0" . $app), 0, 15)));
    }

    private function lockTruthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
