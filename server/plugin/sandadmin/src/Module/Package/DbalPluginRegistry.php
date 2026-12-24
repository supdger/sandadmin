<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Plugin\PluginStateWriter;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\Plugin\PluginResidue;

/**
 * sand_system_plugin 的 DBAL 账本。SQL 口径与 PackageOps::apply 一致：
 * 行存在就更新否则插入；当前网页通道写 installed/uninstalled，N08 状态机扩展态按已装口径识别；
 * host_constraint 记安装时宿主的 kernel_api 版本。
 * 不删数据的卸载同步 suspend 定时任务与扩展位覆盖，安装（含重装
 * 与失败回滚的账本恢复）同步 resume——与网页通道共用同一残留口径。
 */
final class DbalPluginRegistry implements PluginRegistry
{
    private readonly PluginStateWriter $stateWriter;

    public function __construct(private readonly Connection $connection)
    {
        $this->stateWriter = new PluginStateWriter($connection);
    }

    public function installedVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ?'
            . ' AND state IN (\'enabled\', \'disabled\', \'installing\', \'upgrading\', \'uninstalling\', \'broken\', \'installed\')',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT code, version FROM sand_system_plugin'
            . ' WHERE state IN (\'enabled\', \'disabled\', \'installing\', \'upgrading\', \'uninstalling\', \'broken\', \'installed\')',
        );
        $versions = [];
        foreach ($rows as $app => $version) {
            if (is_string($version)) {
                $versions[(string) $app] = $version;
            }
        }

        return $versions;
    }

    /** 生命周期唯一发布口：契约收集成功后把已验证装配指纹切为活动代次。 */
    public function publishExecutionAssembly(string $releaseId): void
    {
        $this->stateWriter->publishAssemblyRelease($releaseId);
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $name, $version, $manifestSha256): void {
            $kept = $connection->fetchOne('SELECT id FROM sand_system_plugin WHERE code = ?', [$app]);
            if ($kept === false) {
                $connection->executeStatement(
                    'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state, state_version)'
                    . ' VALUES (:code, :name, :version, :host, :sha, \'installed\', 0)',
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
            // 状态写与版本/事件推进同事务提交；单行计数器是跨 Worker 可证明的全局单调代次。
            $writer = $this->stateWriter;
            $writer->advanceState($app, $writer->currentAssemblyRelease());
            (new PluginResidue($connection))->resume($app, new \DateTimeImmutable());
        });
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        $this->connection->transactional(function (Connection $connection) use ($app, $purge): void {
            $writer = $this->stateWriter;
            $releaseId = $writer->currentAssemblyRelease();
            if ($purge) {
                // 物理删除也先在同一事务推进计数器并追加状态事件，保证全局版本不因删行倒退。
                $writer->advanceState($app, $releaseId);
                $connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$app]);

                return;
            }
            $connection->executeStatement(
                'UPDATE sand_system_plugin SET state = \'uninstalled\', uninstall_time = CURRENT_TIMESTAMP,'
                . ' update_time = CURRENT_TIMESTAMP WHERE code = ?',
                [$app],
            );
            $writer->advanceState($app, $releaseId);
            (new PluginResidue($connection))->suspend($app, new \DateTimeImmutable());
        });
    }
}
