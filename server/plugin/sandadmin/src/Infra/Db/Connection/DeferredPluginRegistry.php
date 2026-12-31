<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Module\Package\PluginSnapshot;

/**
 * 启动冻结用的宿主插件账本：构造时不解析数据库配置；每次账本读写才经
 * 命名连接注册表取宿主写连接并委托 DBAL 账本。配置缺失或连接故障在首次
 * 真实读写时原样失败，不在冻结期触库。
 */
final class DeferredPluginRegistry implements PluginRegistry
{
    public function __construct(private readonly ConnectionRegistry $connections)
    {
    }

    public function installedVersion(string $app): ?string
    {
        return $this->hostLedger()->installedVersion($app);
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        return $this->hostLedger()->installedVersions();
    }

    /** @return list<string> */
    public function occupiedApps(): array
    {
        return $this->hostLedger()->occupiedApps();
    }

    public function enabledVersion(string $app): ?string
    {
        return $this->hostLedger()->enabledVersion($app);
    }

    public function isExecutable(string $app): bool
    {
        return $this->hostLedger()->isExecutable($app);
    }

    public function beginUpgrade(string $app, PluginSnapshot $snapshot): void
    {
        $this->hostLedger()->beginUpgrade($app, $snapshot);
    }

    public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void
    {
        $this->hostLedger()->finishUpgrade($app, $snapshot, $version, $manifestSha256);
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $this->hostLedger()->recordInstall($app, $name, $version, $manifestSha256);
    }

    public function recordEnable(string $app, ?int $expectedStateVersion = null): void
    {
        $this->hostLedger()->recordEnable($app, $expectedStateVersion);
    }

    public function recordDisable(string $app): void
    {
        $this->hostLedger()->recordDisable($app);
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        $this->hostLedger()->recordUninstall($app, $purge);
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        return $this->hostLedger()->snapshot($app);
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void
    {
        $this->hostLedger()->restore($app, $snapshot, $expectedStateVersion);
    }

    private function hostLedger(): DbalPluginRegistry
    {
        return new DbalPluginRegistry($this->connections->host());
    }
}
