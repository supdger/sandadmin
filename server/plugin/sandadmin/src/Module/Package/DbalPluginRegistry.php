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
 * sand_system_plugin 与 sand_system_plugin_object 的 DBAL 权威账本。
 * 同时兼容 0001 基线表（installed/uninstalled）与 N01 扩展表（7 态 + state_version + 所有权表）；
 * enabledVersion()/isExecutable() 每次权威查库，落实 P0-06 0 延迟停用底线。
 */
final class DbalPluginRegistry implements LifecycleRegistry
{
    private ?bool $extendedSchema = null;

    private ?bool $ownershipTable = null;

    private ?LifecycleAuditWriter $auditWriter = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function installedVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ?'
            . ' AND state IN (\'installed\', \'enabled\', \'disabled\', \'upgrading\', \'uninstalling\')',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT code, version FROM sand_system_plugin'
            . ' WHERE state IN (\'installed\', \'enabled\', \'disabled\', \'upgrading\', \'uninstalling\')',
        );
        $versions = [];
        foreach ($rows as $app => $version) {
            if (is_string($version)) {
                $versions[(string) $app] = $version;
            }
        }

        return $versions;
    }

    public function enabledVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state IN (\'installed\', \'enabled\')',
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
            $this->selectColumnsSql() . ' FROM sand_system_plugin WHERE code = ?',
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
            $this->selectColumnsSql() . ' FROM sand_system_plugin ORDER BY code ASC',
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

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        if ($this->hasExtendedSchema()) {
            $existing = $this->pluginRecord($app);
            $record = new PluginRecord(
                code: $app,
                name: $name,
                version: $version,
                state: $existing !== null && $existing->state !== PluginState::Uninstalled ? $existing->state : PluginState::Disabled,
                resumeState: null,
                desiredState: $existing !== null && $existing->state !== PluginState::Uninstalled ? $existing->desiredState : PluginState::Disabled,
                stateVersion: $existing !== null ? $existing->stateVersion + 1 : 1,
                activeReleaseId: $existing?->activeReleaseId,
                pendingReleaseId: null,
                manifestSha256: $manifestSha256,
                packageSha256: $existing?->packageSha256,
                publisherKeyId: $existing?->publisherKeyId,
                dbRequirements: $existing !== null ? $existing->dbRequirements : [],
                migrationNamespace: $existing?->migrationNamespace,
                lastRequestId: $existing?->lastRequestId,
                residue: null,
                lastErrorCode: null,
            );
            $this->connection->transactional(function (Connection $connection) use ($record, $existing, $app): void {
                $this->saveRecord($record);
                if ($existing === null || $existing->state === PluginState::Uninstalled) {
                    $this->syncResidue($connection, $app, true);
                }
            });

            return;
        }

        $this->connection->transactional(function (Connection $connection) use ($app, $name, $version, $manifestSha256): void {
            $kept = $connection->fetchOne('SELECT id FROM sand_system_plugin WHERE code = ?', [$app]);
            if ($kept === false) {
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
                    . ' VALUES (:code, :name, :version, :host, :sha, \'installed\')',
                    [
                        'code' => $app,
                        'name' => $name,
                        'version' => $version,
                        'host' => KernelApiVersion::CURRENT,
                        'sha' => $manifestSha256,
                    ],
                );
            } else {
                // 不删数据的卸载留 uninstalled 行，再装只更新，不插新行
                $connection->executeStatement(
                    'UPDATE sand_system_plugin SET name = :name, version = :version, manifest_sha256 = :sha,'
                    . ' state = \'installed\', uninstall_time = NULL, update_time = CURRENT_TIMESTAMP WHERE code = :code',
                    [
                        'name' => $name,
                        'version' => $version,
                        'sha' => $manifestSha256,
                        'code' => $app,
                    ],
                );
            }
            (new PluginResidue($connection))->resume($app, new \DateTimeImmutable());
        });
    }

    /** 便捷启停口：真实执行仍是原子条件更新，禁用后立即失去执行资格。 */
    public function recordEnable(string $app): void
    {
        if (!$this->hasExtendedSchema()) {
            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app): void {
            $changed = $connection->executeStatement(
                'UPDATE sand_system_plugin SET state = \'enabled\', desired_state = \'enabled\','
                . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = ? AND state = \'disabled\'',
                [$app],
            );
            if ($changed > 0) {
                $this->syncResidue($connection, $app, true);
            }
        });
    }

    public function recordDisable(string $app): void
    {
        if (!$this->hasExtendedSchema()) {
            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app): void {
            $changed = $connection->executeStatement(
                'UPDATE sand_system_plugin SET state = \'disabled\', desired_state = \'disabled\','
                . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = ? AND state = \'enabled\'',
                [$app],
            );
            if ($changed > 0) {
                $this->syncResidue($connection, $app, false);
            }
        });
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        $row = $this->connection->fetchAssociative(
            'SELECT name, version, manifest_sha256, state, desired_state, uninstall_time FROM sand_system_plugin WHERE code = ?',
            [$app],
        );
        if (!is_array($row)) {
            return null;
        }

        return new PluginSnapshot(
            self::text($row, 'name'),
            self::text($row, 'version'),
            self::text($row, 'manifest_sha256'),
            self::text($row, 'state'),
            self::text($row, 'desired_state'),
            is_string($row['uninstall_time'] ?? null) ? $row['uninstall_time'] : null,
        );
    }

    public function restore(string $app, PluginSnapshot $snapshot): void
    {
        if (!$this->hasExtendedSchema()) {
            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app, $snapshot): void {
            $state = $connection->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', [$app]);
            if ($state === false) {
                return;
            }
            $connection->executeStatement(
                'UPDATE sand_system_plugin SET name = :name, version = :version, manifest_sha256 = :sha,'
                . ' state = :state, desired_state = :desired_state, uninstall_time = :uninstall_time,'
                . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = :code',
                [
                    'name' => $snapshot->name,
                    'version' => $snapshot->version,
                    'sha' => $snapshot->manifestSha256,
                    'state' => $snapshot->state,
                    'desired_state' => $snapshot->desiredState,
                    'uninstall_time' => $snapshot->uninstallTime,
                    'code' => $app,
                ],
            );
            if ($snapshot->state === 'uninstalled') {
                $this->syncResidue($connection, $app, false);
            } elseif ($state === 'uninstalled') {
                $this->syncResidue($connection, $app, true);
            }
        });
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        if ($purge) {
            $this->connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);

            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app): void {
            if ($this->hasExtendedSchema()) {
                $connection->executeStatement(
                    'UPDATE sand_system_plugin SET state = \'uninstalled\', desired_state = \'disabled\','
                    . ' resume_state = NULL, active_release_id = NULL, pending_release_id = NULL,'
                    . ' state_version = state_version + 1, uninstall_time = CURRENT_TIMESTAMP,'
                    . ' update_time = CURRENT_TIMESTAMP WHERE code = ?',
                    [$app],
                );
            } else {
                $connection->executeStatement(
                    'UPDATE sand_system_plugin SET state = \'uninstalled\', uninstall_time = CURRENT_TIMESTAMP,'
                    . ' update_time = CURRENT_TIMESTAMP WHERE code = ?',
                    [$app],
                );
            }
            if ($this->hasOwnershipTable()) {
                $connection->executeStatement(
                    'UPDATE sand_system_plugin_object SET ownership_state = :state, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE plugin_code = :code AND ownership_state != :purged',
                    [
                        'state' => OwnershipRecord::STATE_RETAINED,
                        'code' => $app,
                        'purged' => OwnershipRecord::STATE_PURGED,
                    ],
                );
            }
            $this->syncResidue($connection, $app, false);
        });
    }

    public function saveRecord(PluginRecord $record, ?int $expectedStateVersion = null): PluginRecord
    {
        if (!$this->hasExtendedSchema()) {
            if ($record->state === PluginState::Uninstalled) {
                $this->recordUninstall($record->code, false);
            } elseif ($record->state->isInstalled()) {
                $this->recordInstall($record->code, $record->name, $record->version, $record->manifestSha256);
            }

            return $this->pluginRecord($record->code) ?? $record;
        }

        $this->connection->transactional(function (Connection $connection) use ($record, $expectedStateVersion): void {
            $existing = $connection->fetchAssociative(
                'SELECT id, state_version FROM sand_system_plugin WHERE code = ?',
                [$record->code],
            );
            $dbReqsJson = json_encode($record->dbRequirements, JSON_UNESCAPED_SLASHES);
            $residueJson = $record->residue === null ? null : json_encode($record->residue, JSON_UNESCAPED_SLASHES);
            $uninstallTimeSql = $record->state === PluginState::Uninstalled ? 'CURRENT_TIMESTAMP' : 'NULL';
            if (!is_array($existing)) {
                if ($expectedStateVersion !== null) {
                    throw new LifecycleException(ErrorCodeRegistry::STALE_VERSION, 'state', [$record->code]);
                }
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin ('
                    . 'code, name, version, host_constraint, manifest_sha256, state,'
                    . ' resume_state, desired_state, state_version, active_release_id, pending_release_id,'
                    . ' package_sha256, publisher_key_id, database_requirements, migration_namespace,'
                    . ' last_request_id, residue, last_error_code'
                    . ') VALUES ('
                    . ':code, :name, :version, :host, :sha, :state,'
                    . ' :resume_state, :desired_state, :state_version, :active_release_id, :pending_release_id,'
                    . ' :package_sha256, :publisher_key_id, :db_reqs, :migration_namespace,'
                    . ' :last_request_id, :residue, :last_error_code'
                    . ')',
                    [
                        'code' => $record->code,
                        'name' => $record->name,
                        'version' => $record->version,
                        'host' => KernelApiVersion::CURRENT,
                        'sha' => $record->manifestSha256,
                        'state' => $record->state->value,
                        'resume_state' => $record->resumeState?->value,
                        'desired_state' => $record->desiredState->value,
                        'state_version' => max(1, $record->stateVersion),
                        'active_release_id' => $record->activeReleaseId,
                        'pending_release_id' => $record->pendingReleaseId,
                        'package_sha256' => $record->packageSha256,
                        'publisher_key_id' => $record->publisherKeyId,
                        'db_reqs' => is_string($dbReqsJson) ? $dbReqsJson : '{}',
                        'migration_namespace' => $record->migrationNamespace,
                        'last_request_id' => $record->lastRequestId,
                        'residue' => is_string($residueJson) ? $residueJson : null,
                        'last_error_code' => $record->lastErrorCode,
                    ],
                );
            } else {
                $prevVer = is_numeric($existing['state_version'] ?? null) ? (int) $existing['state_version'] : 1;
                $nextVer = max($prevVer + 1, $record->stateVersion);
                $affected = $connection->executeStatement(
                    'UPDATE sand_system_plugin SET'
                    . ' name = :name, version = :version, manifest_sha256 = :sha, state = :state,'
                    . ' resume_state = :resume_state, desired_state = :desired_state, state_version = :state_version,'
                    . ' active_release_id = :active_release_id, pending_release_id = :pending_release_id,'
                    . ' package_sha256 = :package_sha256, publisher_key_id = :publisher_key_id,'
                    . ' database_requirements = :db_reqs, migration_namespace = :migration_namespace,'
                    . ' last_request_id = :last_request_id, residue = :residue, last_error_code = :last_error_code,'
                    . ' uninstall_time = ' . $uninstallTimeSql . ', update_time = CURRENT_TIMESTAMP'
                    . ' WHERE code = :code AND state_version = :expected_state_version',
                    [
                        'code' => $record->code,
                        'name' => $record->name,
                        'version' => $record->version,
                        'sha' => $record->manifestSha256,
                        'state' => $record->state->value,
                        'resume_state' => $record->resumeState?->value,
                        'desired_state' => $record->desiredState->value,
                        'state_version' => $nextVer,
                        'active_release_id' => $record->activeReleaseId,
                        'pending_release_id' => $record->pendingReleaseId,
                        'package_sha256' => $record->packageSha256,
                        'publisher_key_id' => $record->publisherKeyId,
                        'db_reqs' => is_string($dbReqsJson) ? $dbReqsJson : '{}',
                        'migration_namespace' => $record->migrationNamespace,
                        'last_request_id' => $record->lastRequestId,
                        'residue' => is_string($residueJson) ? $residueJson : null,
                        'last_error_code' => $record->lastErrorCode,
                        'expected_state_version' => $expectedStateVersion ?? $prevVer,
                    ],
                );
                if ($affected === 0) {
                    throw new LifecycleException(ErrorCodeRegistry::STALE_VERSION, 'state', [$record->code]);
                }
            }
            if ($record->state === PluginState::Uninstalled) {
                $this->syncResidue($connection, $record->code, false);
            }
        });

        return $this->pluginRecord($record->code) ?? $record;
    }

    /** @param array<string, mixed> $patch */
    public function transitionState(
        string $app,
        PluginState $target,
        array $patch = [],
        ?int $expectedStateVersion = null,
        ?LifecycleTask $auditTask = null,
    ): PluginRecord {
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

            return $this->saveRecord($this->applyPatch($base, $target, $patch));
        }
        if ($existing->state !== $target && !$existing->state->canTransitionTo($target)) {
            throw new LifecycleException(
                ErrorCodeRegistry::PLUGIN_STATE_INVALID,
                'state',
                [$app . ': ' . $existing->state->value . ' -> ' . $target->value],
            );
        }

        $next = $this->applyPatch($existing, $target, $patch);
        $stateVersion = $expectedStateVersion ?? $existing->stateVersion;
        if (!$auditTask instanceof LifecycleTask || !self::auditTransitionMatches($auditTask, $app, $target)) {
            return $this->saveRecord($next, $stateVersion);
        }

        /** @var PluginRecord $saved */
        $saved = $this->connection->transactional(function () use ($next, $stateVersion, $auditTask): PluginRecord {
            $saved = $this->saveRecord($next, $stateVersion);
            $this->auditWriter()->recordTerminal($auditTask, LifecycleTask::STATE_SUCCEEDED);

            return $saved;
        });

        return $saved;
    }

    private static function auditTransitionMatches(LifecycleTask $task, string $app, PluginState $target): bool
    {
        if ($task->targetCode !== $app) {
            return false;
        }

        return ($task->kind === 'plugin_enable' && $target === PluginState::Enabled)
            || ($task->kind === 'plugin_disable' && $target === PluginState::Disabled);
    }

    private function auditWriter(): LifecycleAuditWriter
    {
        return $this->auditWriter ??= new LifecycleAuditWriter($this->connection);
    }

    /** @param list<OwnershipRecord> $entries */
    public function recordOwnership(string $app, array $entries): void
    {
        if (!$this->hasOwnershipTable() || $entries === []) {
            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app, $entries): void {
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
        });
    }

    /** @return list<OwnershipRecord> */
    public function ownedObjects(string $app): array
    {
        if (!$this->hasOwnershipTable()) {
            return [];
        }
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

    public function markObjectsState(string $app, string $ownershipState): void
    {
        if (!$this->hasOwnershipTable()) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_plugin_object SET ownership_state = :state, update_time = CURRENT_TIMESTAMP'
            . ' WHERE plugin_code = :code',
            ['state' => $ownershipState, 'code' => $app],
        );
    }

    public function purgePlugin(string $app): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app): void {
            if ($this->hasOwnershipTable()) {
                $connection->executeStatement(
                    'UPDATE sand_system_plugin_object SET ownership_state = :state, update_time = CURRENT_TIMESTAMP'
                    . ' WHERE plugin_code = :code',
                    ['state' => OwnershipRecord::STATE_PURGED, 'code' => $app],
                );
            }
            $connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);
        });
    }

    /** @param array<string, mixed> $patch */
    private function applyPatch(PluginRecord $base, PluginState $target, array $patch): PluginRecord
    {
        $resume = array_key_exists('resume_state', $patch)
            ? ($patch['resume_state'] instanceof PluginState
                ? $patch['resume_state']
                : (is_string($patch['resume_state']) ? PluginState::tryFromStorage($patch['resume_state']) : null))
            : $base->resumeState;
        $desired = array_key_exists('desired_state', $patch)
            ? ($patch['desired_state'] instanceof PluginState
                ? $patch['desired_state']
                : (is_string($patch['desired_state']) ? (PluginState::tryFromStorage($patch['desired_state']) ?? $base->desiredState) : $base->desiredState))
            : $base->desiredState;
        $dbReqs = $base->dbRequirements;
        if (is_array($patch['database_requirements'] ?? null)) {
            $dbReqs = [];
            foreach ($patch['database_requirements'] as $k => $v) {
                $dbReqs[(string) $k] = $v;
            }
        }
        $residue = $base->residue;
        if (array_key_exists('residue', $patch)) {
            if (is_array($patch['residue'])) {
                $residue = [];
                foreach ($patch['residue'] as $k => $v) {
                    $residue[(string) $k] = $v;
                }
            } else {
                $residue = null;
            }
        }

        return new PluginRecord(
            code: $base->code,
            name: is_string($patch['name'] ?? null) ? $patch['name'] : $base->name,
            version: is_string($patch['version'] ?? null) ? $patch['version'] : $base->version,
            state: $target,
            resumeState: $resume,
            desiredState: $desired,
            stateVersion: $base->stateVersion + 1,
            activeReleaseId: array_key_exists('active_release_id', $patch)
                ? (is_string($patch['active_release_id']) ? $patch['active_release_id'] : null)
                : $base->activeReleaseId,
            pendingReleaseId: array_key_exists('pending_release_id', $patch)
                ? (is_string($patch['pending_release_id']) ? $patch['pending_release_id'] : null)
                : $base->pendingReleaseId,
            manifestSha256: is_string($patch['manifest_sha256'] ?? null) ? $patch['manifest_sha256'] : $base->manifestSha256,
            packageSha256: array_key_exists('package_sha256', $patch)
                ? (is_string($patch['package_sha256']) ? $patch['package_sha256'] : null)
                : $base->packageSha256,
            publisherKeyId: array_key_exists('publisher_key_id', $patch)
                ? (is_string($patch['publisher_key_id']) ? $patch['publisher_key_id'] : null)
                : $base->publisherKeyId,
            dbRequirements: $dbReqs,
            migrationNamespace: array_key_exists('migration_namespace', $patch)
                ? (is_string($patch['migration_namespace']) ? $patch['migration_namespace'] : null)
                : $base->migrationNamespace,
            lastRequestId: array_key_exists('last_request_id', $patch)
                ? (is_numeric($patch['last_request_id']) ? (int) $patch['last_request_id'] : null)
                : $base->lastRequestId,
            residue: $residue,
            lastErrorCode: array_key_exists('last_error_code', $patch)
                ? (is_string($patch['last_error_code']) ? $patch['last_error_code'] : null)
                : $base->lastErrorCode,
        );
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

    private function syncResidue(Connection $connection, string $app, bool $resume): void
    {
        $residue = new PluginResidue($connection);
        if ($resume) {
            $residue->resume($app, new \DateTimeImmutable());
        } else {
            $residue->suspend($app, new \DateTimeImmutable());
        }
    }

    private function selectColumnsSql(): string
    {
        if ($this->hasExtendedSchema()) {
            return 'SELECT code, name, version, manifest_sha256, state, resume_state, desired_state,'
                . ' state_version, active_release_id, pending_release_id, package_sha256, publisher_key_id,'
                . ' database_requirements, migration_namespace, last_request_id, residue, last_error_code';
        }

        return 'SELECT code, name, version, manifest_sha256, state';
    }

    private function hasExtendedSchema(): bool
    {
        if ($this->extendedSchema !== null) {
            return $this->extendedSchema;
        }
        try {
            $columns = $this->connection->createSchemaManager()->listTableColumns('sand_system_plugin');
            $this->extendedSchema = array_key_exists('state_version', $columns);
        } catch (\Throwable) {
            $this->extendedSchema = false;
        }

        return $this->extendedSchema;
    }

    private function hasOwnershipTable(): bool
    {
        if ($this->ownershipTable !== null) {
            return $this->ownershipTable;
        }
        try {
            $this->ownershipTable = $this->connection->createSchemaManager()->tablesExist(['sand_system_plugin_object']);
        } catch (\Throwable) {
            $this->ownershipTable = false;
        }

        return $this->ownershipTable;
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
