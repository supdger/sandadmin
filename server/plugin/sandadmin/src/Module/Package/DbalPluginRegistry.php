<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\Plugin\PluginResidue;

/**
 * sand_system_plugin 的 DBAL 账本，网页通道与离线包执行器共用。state 使用七态模型；Expand 版本内
 * 启用态仍落 installed（desired_state=enabled），免 down 切回上一版制品时插件不下线。
 * 首装与卸载后重装保持 disabled 并独立启用；升级保持动作前启停状态。host_constraint 记 kernel_api。
 * 不删数据的卸载 suspend 定时任务与扩展位覆盖，独立启用时才 resume。
 */
final class DbalPluginRegistry implements PluginRegistry
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function installedVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state <> \'uninstalled\'',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT code, version FROM sand_system_plugin WHERE state <> \'uninstalled\'',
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

    public function recordUninstall(string $app, bool $purge): void
    {
        if ($purge) {
            $this->connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);

            return;
        }
        $this->connection->transactional(function (Connection $connection) use ($app): void {
            $connection->executeStatement(
                'UPDATE sand_system_plugin SET state = \'uninstalled\', desired_state = \'disabled\','
                . ' state_version = state_version + 1, uninstall_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE code = ?',
                [$app],
            );
            (new PluginResidue($connection))->suspend($app, new \DateTimeImmutable());
        });
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        $row = $this->connection->fetchAssociative(
            'SELECT name, version, manifest_sha256, state, desired_state, uninstall_time, state_version, resume_state FROM sand_system_plugin WHERE code = ?',
            [$app],
        );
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
        );
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $snapshot, $expectedStateVersion): void {
            $state = $connection->fetchOne('SELECT state FROM sand_system_plugin WHERE code = ?', [$app]);
            if ($state === false) {
                return;
            }
            $changed = $connection->executeStatement(
                'UPDATE sand_system_plugin SET name = :name, version = :version, manifest_sha256 = :sha,'
                . ' state = :state, desired_state = :desired_state, uninstall_time = :uninstall_time, resume_state = :resume_state,'
                . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = :code'
                . ($expectedStateVersion !== null ? ' AND state_version = :expected_state_version' : ''),
                [
                    'name' => $snapshot->name,
                    'version' => $snapshot->version,
                    'sha' => $snapshot->manifestSha256,
                    'state' => $snapshot->state,
                    'desired_state' => $snapshot->desiredState,
                    'uninstall_time' => $snapshot->uninstallTime,
                    'resume_state' => $snapshot->resumeState,
                    'code' => $app,
                ] + ($expectedStateVersion !== null ? ['expected_state_version' => $expectedStateVersion] : []),
            );
            if ($expectedStateVersion !== null && $changed !== 1) {
                throw new PluginRegistryConflictException(PackageText::message('registry_restore_conflict', ['app' => $app]));
            }
            $residue = new PluginResidue($connection);
            if ($snapshot->state === 'uninstalled') {
                $residue->suspend($app, new \DateTimeImmutable());
            } elseif ($state === 'uninstalled' && in_array($snapshot->state, ['enabled', 'installed'], true)) {
                $residue->resume($app, new \DateTimeImmutable());
            }
        });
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
}
