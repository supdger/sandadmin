<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\Plugin\PluginResidue;

/**
 * sand_system_plugin 的 DBAL 账本。SQL 口径与 PackageOps::apply 一致：
 * 行存在就更新否则插入，state 使用七态模型且执行面只认 enabled；
 * host_constraint 记安装时宿主的 kernel_api 版本。
 * 不删数据的卸载同步 suspend 定时任务与扩展位覆盖，安装（含重装
 * 与失败回滚的账本恢复）同步 resume——与网页通道共用同一残留口径。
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

    public function enabledVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state = \'enabled\'',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    public function isExecutable(string $app): bool
    {
        return $this->enabledVersion($app) !== null;
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $name, $version, $manifestSha256): void {
            $kept = $connection->fetchOne('SELECT id FROM sand_system_plugin WHERE code = ?', [$app]);
            if ($kept === false) {
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state, desired_state, migration_namespace)'
                    . ' VALUES (:code, :name, :version, :host, :sha, \'enabled\', \'enabled\', :namespace)',
                    [
                        'code' => $app,
                        'namespace' => $app,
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
                    . ' state = \'enabled\', desired_state = \'enabled\', state_version = state_version + 1, migration_namespace = COALESCE(migration_namespace, code),'
                    . ' uninstall_time = NULL, update_time = CURRENT_TIMESTAMP WHERE code = :code',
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

    public function recordEnable(string $app): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_system_plugin SET state = \'enabled\', desired_state = \'enabled\','
            . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = ?',
            [$app],
        );
    }

    public function recordDisable(string $app): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_system_plugin SET state = \'disabled\', desired_state = \'disabled\','
            . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP WHERE code = ?',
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
}
