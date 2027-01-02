<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\Plugin\PluginResidue;

/**
 * sand_system_plugin 与 sand_system_plugin_object 的 DBAL 权威账本，网页通道与唯一执行器共用。
 * state 使用七态模型；Expand 版本内启用态仍落 installed（desired_state=enabled），免 down 切回上一版制品时插件不下线。
 * 首装与卸载后重装保持 disabled 并独立启用；升级保持动作前启停状态。host_constraint 记 kernel_api。
 * 不删数据的卸载 suspend 定时任务与扩展位覆盖，独立启用时才 resume；带租约的写入在同一事务内核验 fence。
 */
final class DbalPluginRegistry implements LifecycleRegistry
{
    private const RECORD_COLUMNS = 'SELECT code, name, version, manifest_sha256, state, resume_state, desired_state,'
        . ' state_version, active_release_id, pending_release_id, package_sha256, publisher_key_id,'
        . ' database_requirements, migration_namespace, last_request_id, residue, last_error_code, uninstall_time';

    public function __construct(
        private readonly Connection $connection,
        private readonly ?LifecycleLeasePort $leasePort = null,
    ) {
    }

    public function installedVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state NOT IN (\'uninstalled\', \'installing\')',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT code, version FROM sand_system_plugin WHERE state NOT IN (\'uninstalled\', \'installing\')',
        );
        $versions = [];
        foreach ($rows as $app => $version) {
            if (is_string($version)) {
                $versions[(string) $app] = $version;
            }
        }

        return $versions;
    }

    /** @return list<string> */
    public function occupiedApps(): array
    {
        $rows = $this->connection->fetchFirstColumn('SELECT code FROM sand_system_plugin ORDER BY code');
        $apps = [];
        foreach ($rows as $app) {
            if (is_string($app) && $app !== '') {
                $apps[] = $app;
            }
        }

        return $apps;
    }

    public function enabledVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state IN (\'enabled\', \'installed\')',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    public function isExecutable(string $app): bool
    {
        return $this->enabledVersion($app) !== null;
    }

    public function pluginRecord(string $app): ?PluginRecord
    {
        $row = $this->connection->fetchAssociative(
            self::RECORD_COLUMNS . ' FROM sand_system_plugin WHERE code = ?',
            [$app],
        );
        if (!is_array($row)) {
            return null;
        }

        return PluginRecord::fromArray($app, $this->normalizeRow($row));
    }

    /** @return list<PluginRecord> */
    public function allRecords(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::RECORD_COLUMNS . ' FROM sand_system_plugin ORDER BY code ASC',
        );
        $records = [];
        foreach ($rows as $row) {
            $code = is_string($row['code'] ?? null) ? $row['code'] : '';
            if ($code !== '') {
                $records[] = PluginRecord::fromArray($code, $this->normalizeRow($row));
            }
        }

        return $records;
    }

    public function beginUpgrade(string $app, PluginSnapshot $snapshot): void
    {
        $resume = self::resumeState($app, $snapshot);
        if ($snapshot->stateVersion === null) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $changed = $this->connection->executeStatement(
            'UPDATE sand_system_plugin SET state = \'upgrading\', resume_state = :resume,'
            . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = :code'
            . ' AND state = :state AND desired_state = :desired_state AND version = :version'
            . ' AND manifest_sha256 = :sha AND state_version = :state_version AND resume_state IS NULL',
            [
                'code' => $app,
                'resume' => $resume,
                'state' => $snapshot->state,
                'desired_state' => $snapshot->desiredState,
                'version' => $snapshot->version,
                'sha' => $snapshot->manifestSha256,
                'state_version' => $snapshot->stateVersion,
            ],
        );
        if ((int) $changed !== 1) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
    }

    public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void
    {
        $resume = self::resumeState($app, $snapshot);
        $row = $this->connection->fetchAssociative(
            'SELECT version, manifest_sha256, state, resume_state, state_version FROM sand_system_plugin WHERE code = ?',
            [$app],
        );
        if (!is_array($row)) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $targetMatches = $row['version'] === $version && $row['manifest_sha256'] === $manifestSha256;
        if ($row['state'] !== 'upgrading') {
            // committed 已落盘后，账本稳定在新版即视为结案；之后的人工启停不再回写。
            if ($targetMatches && $row['resume_state'] === null) {
                return;
            }
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        if (!$targetMatches || $row['resume_state'] !== $resume || !is_numeric($row['state_version'])) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
        $changed = $this->connection->executeStatement(
            'UPDATE sand_system_plugin SET state = :state, desired_state = :desired_state, resume_state = NULL,'
            . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = :code'
            . ' AND state = \'upgrading\' AND resume_state = :resume AND version = :version'
            . ' AND manifest_sha256 = :sha AND state_version = :state_version',
            [
                'state' => $snapshot->state,
                'desired_state' => $snapshot->desiredState,
                'code' => $app,
                'resume' => $resume,
                'version' => $version,
                'sha' => $manifestSha256,
                'state_version' => (int) $row['state_version'],
            ],
        );
        if ((int) $changed !== 1) {
            throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
        }
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $name, $version, $manifestSha256): void {
            $state = $connection->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', [$app]);
            $values = ['name' => $name, 'version' => $version, 'sha' => $manifestSha256, 'code' => $app];
            if ($state === false) {
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state, desired_state, migration_namespace)'
                    . ' VALUES (:code, :name, :version, :host, :sha, \'disabled\', \'disabled\', :namespace)',
                    $values + ['host' => KernelApiVersion::CURRENT, 'namespace' => $app],
                );
            } else {
                // 不删数据的卸载留 uninstalled 行，再装只更新，不插新行；升级不碰启停字段
                $connection->executeStatement(
                    'UPDATE sand_system_plugin SET name = :name, version = :version, manifest_sha256 = :sha,'
                    . ($state === 'uninstalled' ? ' state = \'disabled\', desired_state = \'disabled\', uninstall_time = NULL, resume_state = NULL,' : '')
                    . ' state_version = state_version + 1, migration_namespace = COALESCE(migration_namespace, code),'
                    . ' update_time = CURRENT_TIMESTAMP WHERE code = :code',
                    $values,
                );
            }
        });
    }

    public function recordEnable(string $app, ?int $expectedStateVersion = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $expectedStateVersion): void {
            $changed = $connection->executeStatement(
                // 旧制品只认 installed；改写 enabled 要等 Contract 版本执行独立回填脚本
                'UPDATE sand_system_plugin SET state = \'installed\', desired_state = \'enabled\','
                . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = ? AND state = \'disabled\''
                . ($expectedStateVersion !== null ? ' AND state_version = ?' : ''),
                $expectedStateVersion !== null ? [$app, $expectedStateVersion] : [$app],
            );
            if ($changed > 0) {
                // 旧版回填为 disabled 的插件可能带着卸载残留，放行时一并恢复
                (new PluginResidue($connection))->resume($app, new \DateTimeImmutable());
            }
        });
    }

    public function recordDisable(string $app): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_system_plugin SET state = \'disabled\', desired_state = \'disabled\','
            . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = ? AND state IN (\'enabled\', \'installed\')',
            [$app],
        );
    }

    public function recordUninstall(string $app, bool $purge, ?LifecycleLease $lease = null): void
    {
        if ($purge) {
            $this->connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);

            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app, $lease): void {
            $this->guardLease($lease, $connection);
            $connection->executeStatement(
                'UPDATE sand_system_plugin SET state = \'uninstalled\', desired_state = \'disabled\','
                . ' resume_state = NULL, active_release_id = NULL, pending_release_id = NULL, last_error_code = NULL,'
                . ' state_version = state_version + 1, uninstall_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE code = ?',
                [$app],
            );
            $this->updateOwnership($connection, $app, OwnershipRecord::STATE_RETAINED);
            (new PluginResidue($connection))->suspend($app, new \DateTimeImmutable());
            $this->guardLease($lease, $connection);
        });
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        $row = $this->connection->fetchAssociative(self::RECORD_COLUMNS . ' FROM sand_system_plugin WHERE code = ?', [$app]);
        if ($row === false) {
            return null;
        }

        return new PluginSnapshot(
            self::text($row, 'name'),
            self::text($row, 'version'),
            self::text($row, 'manifest_sha256'),
            self::text($row, 'state'),
            self::text($row, 'desired_state'),
            is_string($row['uninstall_time']) ? $row['uninstall_time'] : null,
            is_numeric($row['state_version']) ? (int) $row['state_version'] : null,
            is_string($row['resume_state']) ? $row['resume_state'] : null,
            PluginRecord::fromArray($app, $row),
        );
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null, ?LifecycleLease $lease = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $snapshot, $expectedStateVersion, $lease): void {
            $this->guardLease($lease, $connection);
            $state = $connection->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', [$app]);
            if ($state === false) {
                return;
            }
            $columns = [
                'name' => $snapshot->name,
                'version' => $snapshot->version,
                'manifest_sha256' => $snapshot->manifestSha256,
                'state' => $snapshot->state,
                'desired_state' => $snapshot->desiredState,
                'uninstall_time' => $snapshot->uninstallTime,
                'resume_state' => $snapshot->resumeState,
            ] + ($snapshot->record === null ? [] : self::lifecycleColumns($snapshot->record));
            $changed = $connection->executeStatement(
                'UPDATE sand_system_plugin SET ' . self::assignments($columns)
                . ', state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = :code'
                . ($expectedStateVersion !== null ? ' AND state_version = :expected_state_version' : ''),
                $columns + ['code' => $app]
                    + ($expectedStateVersion !== null ? ['expected_state_version' => $expectedStateVersion] : []),
            );
            if ($expectedStateVersion !== null && $changed !== 1) {
                throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
            }
            $uninstalled = $snapshot->state === 'uninstalled';
            $this->updateOwnership($connection, $app, $uninstalled ? OwnershipRecord::STATE_RETAINED : OwnershipRecord::STATE_ACTIVE);
            $residue = new PluginResidue($connection);
            if ($uninstalled) {
                $residue->suspend($app, new \DateTimeImmutable());
            } elseif (self::suspends($state) && in_array($snapshot->state, ['enabled', 'installed'], true)) {
                $residue->resume($app, new \DateTimeImmutable());
            }
            $this->guardLease($lease, $connection);
        });
    }

    public function saveRecord(PluginRecord $record, ?LifecycleLease $lease = null, ?int $expectedStateVersion = null, ?PluginState $expectedState = null): PluginRecord
    {
        $this->connection->transactional(function (Connection $connection) use ($record, $lease, $expectedStateVersion, $expectedState): void {
            $this->guardLease($lease, $connection);
            $columns = [
                'name' => $record->name,
                'version' => $record->version,
                'manifest_sha256' => $record->manifestSha256,
                'state' => $record->state->storageValue(),
                'desired_state' => $record->desiredState->value,
            ] + self::lifecycleColumns($record);
            $current = $connection->fetchAssociative('SELECT state, state_version FROM sand_system_plugin WHERE code = ?', [$record->code]);
            if ($current === false) {
                $columns += ['code' => $record->code, 'host_constraint' => KernelApiVersion::CURRENT, 'state_version' => max(1, $record->stateVersion)];
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin (' . implode(', ', array_keys($columns)) . ') VALUES (:' . implode(', :', array_keys($columns)) . ')',
                    $columns,
                );
            } else {
                $columns['state_version'] = max((is_numeric($current['state_version']) ? (int) $current['state_version'] : 0) + 1, $record->stateVersion);
                $changed = $connection->executeStatement(
                    'UPDATE sand_system_plugin SET ' . self::assignments($columns)
                    . ', uninstall_time = ' . ($record->state === PluginState::Uninstalled ? 'CURRENT_TIMESTAMP' : 'NULL')
                    . ', update_time = CURRENT_TIMESTAMP WHERE code = :code'
                    . ($expectedStateVersion !== null ? ' AND state_version = :expected_state_version' : '')
                    . ($expectedState !== null ? ' AND state IN (\'' . implode('\', \'', $expectedState->storageValues()) . '\')' : ''),
                    $columns + ['code' => $record->code]
                        + ($expectedStateVersion !== null ? ['expected_state_version' => $expectedStateVersion] : []),
                );
                if ($changed < 1) {
                    throw new LifecycleException(ErrorCodeRegistry::STALE_VERSION, 'state_version', [$record->code]);
                }
            }
            $residue = new PluginResidue($connection);
            if ($record->state === PluginState::Enabled && ($current === false || self::suspends($current['state']))) {
                $residue->resume($record->code, new \DateTimeImmutable());
            } elseif ($record->state === PluginState::Disabled || $record->state === PluginState::Uninstalled) {
                $residue->suspend($record->code, new \DateTimeImmutable());
            }
            $this->guardLease($lease, $connection);
        });

        return $this->pluginRecord($record->code) ?? $record;
    }

    /** @param array<string, mixed> $patch */
    public function transitionState(string $app, PluginState $target, array $patch = [], ?LifecycleLease $lease = null): PluginRecord
    {
        $existing = $this->pluginRecord($app);
        if ($existing === null) {
            if ($target !== PluginState::Installing) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, 'state', [$app]);
            }
            $base = new PluginRecord(
                code: $app,
                name: is_string($patch['name'] ?? null) ? $patch['name'] : $app,
                version: is_string($patch['version'] ?? null) ? $patch['version'] : '0.0.0',
                state: PluginState::Installing,
                desiredState: PluginState::Disabled,
                stateVersion: 1,
                manifestSha256: is_string($patch['manifest_sha256'] ?? null) ? $patch['manifest_sha256'] : '',
            );

            return $this->saveRecord($base->patched($target, $patch), $lease, 1, PluginState::Installing);
        }
        if ($existing->state !== $target && !$existing->state->canTransitionTo($target)) {
            throw new LifecycleException(
                ErrorCodeRegistry::PLUGIN_STATE_INVALID,
                'state',
                [$app . ': ' . $existing->state->value . ' -> ' . $target->value],
            );
        }

        return $this->saveRecord($existing->patched($target, $patch), $lease, $existing->stateVersion, $existing->state);
    }

    /** @param list<OwnershipRecord> $entries */
    public function recordOwnership(string $app, array $entries, ?LifecycleLease $lease = null): void
    {
        if ($entries === []) {
            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app, $entries, $lease): void {
            $this->guardLease($lease, $connection);
            foreach ($entries as $entry) {
                if ($entry->pluginCode !== $app) {
                    throw new LifecycleException(
                        ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                        'ownership',
                        [$entry->objectName . ' != ' . $app],
                    );
                }
                $row = $connection->fetchAssociative(
                    'SELECT id, plugin_code, ownership_state FROM sand_system_plugin_object'
                    . ' WHERE database_identity = :db AND schema_name = :schema'
                    . ' AND object_type = :type AND object_name = :name',
                    [
                        'db' => $entry->databaseIdentity,
                        'schema' => $entry->schemaName,
                        'type' => $entry->objectType,
                        'name' => $entry->objectName,
                    ],
                );
                if (is_array($row)) {
                    $owner = is_string($row['plugin_code'] ?? null) ? $row['plugin_code'] : '';
                    $state = is_string($row['ownership_state'] ?? null) ? $row['ownership_state'] : '';
                    if ($owner !== $app && $state !== OwnershipRecord::STATE_PURGED) {
                        throw new LifecycleException(
                            ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION,
                            'ownership',
                            [$entry->objectName . ' owned by ' . $owner],
                        );
                    }
                    $connection->executeStatement(
                        'UPDATE sand_system_plugin_object SET plugin_code = :code, connection_name = :conn,'
                        . ' migration_namespace = :ns, migration_version = :ver, definition_hash = :hash,'
                        . ' created_request_id = :req, ownership_state = :state, update_time = CURRENT_TIMESTAMP'
                        . ' WHERE id = :id',
                        [
                            'code' => $app,
                            'conn' => $entry->connectionName,
                            'ns' => $entry->migrationNamespace,
                            'ver' => $entry->migrationVersion,
                            'hash' => $entry->definitionHash,
                            'req' => $entry->createdRequestId,
                            'state' => $entry->ownershipState,
                            'id' => $row['id'],
                        ],
                    );
                    continue;
                }
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin_object ('
                    . 'plugin_code, connection_name, database_identity, schema_name, object_type, object_name,'
                    . ' migration_namespace, migration_version, definition_hash, created_request_id, ownership_state'
                    . ') VALUES ('
                    . ':code, :conn, :db, :schema, :type, :name, :ns, :ver, :hash, :req, :state'
                    . ')',
                    [
                        'code' => $app,
                        'conn' => $entry->connectionName,
                        'db' => $entry->databaseIdentity,
                        'schema' => $entry->schemaName,
                        'type' => $entry->objectType,
                        'name' => $entry->objectName,
                        'ns' => $entry->migrationNamespace,
                        'ver' => $entry->migrationVersion,
                        'hash' => $entry->definitionHash,
                        'req' => $entry->createdRequestId,
                        'state' => $entry->ownershipState,
                    ],
                );
            }
            $this->guardLease($lease, $connection);
        });
    }

    /** @return list<OwnershipRecord> */
    public function ownedObjects(string $app): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT plugin_code, connection_name, database_identity, schema_name, object_type, object_name,'
            . ' migration_namespace, migration_version, definition_hash, created_request_id, ownership_state'
            . ' FROM sand_system_plugin_object WHERE plugin_code = ? ORDER BY id ASC',
            [$app],
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = OwnershipRecord::fromArray($this->normalizeRow($row));
        }

        return $items;
    }

    public function markObjectsState(string $app, string $ownershipState, ?LifecycleLease $lease = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $ownershipState, $lease): void {
            $this->guardLease($lease, $connection);
            $this->updateOwnership($connection, $app, $ownershipState);
            $this->guardLease($lease, $connection);
        });
    }

    public function purgePlugin(string $app, ?LifecycleLease $lease = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $lease): void {
            $this->guardLease($lease, $connection);
            $this->updateOwnership($connection, $app, OwnershipRecord::STATE_PURGED);
            $connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);
            $this->guardLease($lease, $connection);
        });
    }

    /** 只有停用与卸载会挂起定时任务和扩展位；升级途中没有挂起过，回到启用态不得顺手恢复。 */
    private static function suspends(mixed $state): bool
    {
        return !in_array($state, ['enabled', 'installed', 'upgrading'], true);
    }

    /** 已确认删除的对象不再改回其他状态。 */
    private function updateOwnership(Connection $connection, string $app, string $state): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_plugin_object SET ownership_state = ?, update_time = CURRENT_TIMESTAMP'
            . ' WHERE plugin_code = ? AND ownership_state <> \'purged\'',
            [$state, $app],
        );
    }

    /** @return array<string, int|string|null> */
    private static function lifecycleColumns(PluginRecord $record): array
    {
        return [
            'resume_state' => $record->resumeState?->value,
            'active_release_id' => $record->activeReleaseId,
            'pending_release_id' => $record->pendingReleaseId,
            'package_sha256' => $record->packageSha256,
            'publisher_key_id' => $record->publisherKeyId,
            'database_requirements' => json_encode((object) $record->dbRequirements, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'migration_namespace' => $record->migrationNamespace,
            'last_request_id' => $record->lastRequestId,
            'residue' => $record->residue === null ? null : json_encode((object) $record->residue, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'last_error_code' => $record->lastErrorCode,
        ];
    }

    /** @param array<string, mixed> $columns */
    private static function assignments(array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => $column . ' = :' . $column, array_keys($columns)));
    }

    private function guardLease(?LifecycleLease $lease, Connection $connection): void
    {
        if ($lease === null) {
            return;
        }
        if ($this->leasePort === null) {
            throw new LifecycleException(
                ErrorCodeRegistry::LIFECYCLE_LEASE_LOST,
                'lease',
                ['registry is missing lease fencing; refusing protected write'],
            );
        }
        $this->leasePort->guard($lease, $connection);
    }

    private static function resumeState(string $app, PluginSnapshot $snapshot): string
    {
        // Expand 期旧行的 desired_state 只是 0045 加的列默认值，不是停用证据：
        // 旧两态没有插件级停用动作，权威口径（legacy_plugin_state_to_enabled 回填）
        // 是旧 installed 一律按 enabled，回填脚本在 Contract 版本才执行，期间升级不能卡死
        if (in_array($snapshot->state, ['enabled', 'installed'], true)) {
            return 'enabled';
        }
        if ($snapshot->state === 'disabled' && $snapshot->desiredState === 'disabled') {
            return 'disabled';
        }
        throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException('sand_system_plugin.' . $column . ' must be a string');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }
}
