<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;

/**
 * sand_system_plugin 的 CLI 读取账本。写账全部委托 PackageOps 的唯一内核，
 * 让安装登记、五态生命周期与残留任务在同一事务里落账；本类不再复制网页通道 SQL。
 */
final class DbalPluginRegistry implements PluginRegistry
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function installedVersion(string $app): ?string
    {
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state = \'installed\'',
            [$app],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT code, version FROM sand_system_plugin WHERE state = \'installed\'',
        );
        $versions = [];
        foreach ($rows as $app => $version) {
            if (is_string($version)) {
                $versions[(string) $app] = $version;
            }
        }

        return $versions;
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        (new PackageOps($this->connection))->recordPluginInstall($app, $name, $version, $manifestSha256);
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        (new PackageOps($this->connection))->recordPluginUninstall($app, $purge);
    }
}
