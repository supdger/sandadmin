<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Application\Plugin\DbalPluginStore;
use Sandadmin\Application\Plugin\PluginRuntimeStatusService;
use Sandadmin\Domain\Plugin\PluginInvalidationBusInterface;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 启动冻结用的宿主插件账本与运行状态服务：构造时不解析数据库配置；
 * 每次读写才经命名连接注册表取宿主写连接。显式区分 installedVersion()、
 * enabledVersion() 与 isExecutable()，确保停用插件不被误判为已卸载且新请求零放行。
 */
final class DeferredPluginRegistry implements PluginRegistry, PluginRuntimeStatusInterface
{
    private ?PluginRuntimeStatusService $runtimeStatus = null;

    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly ?PluginInvalidationBusInterface $invalidationBus = null,
    ) {
    }

    public function installedVersion(string $app): ?string
    {
        return $this->statusService()->installedVersion($app);
    }

    public function enabledVersion(string $pluginCode): ?string
    {
        return $this->statusService()->enabledVersion($pluginCode);
    }

    public function isExecutable(string $pluginCode): bool
    {
        return $this->statusService()->isExecutable($pluginCode);
    }

    public function stateVersion(string $pluginCode): int
    {
        return $this->statusService()->stateVersion($pluginCode);
    }

    public function globalStateVersion(): int
    {
        return $this->statusService()->globalStateVersion();
    }

    public function runtimeSnapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        return $this->statusService()->runtimeSnapshot($pluginCode);
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        return $this->hostLedger()->installedVersions();
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $this->hostLedger()->recordInstall($app, $name, $version, $manifestSha256);
        $this->statusService()->notifyStateChanged($app, $this->statusService()->stateVersion($app));
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        $this->hostLedger()->recordUninstall($app, $purge);
        $this->statusService()->notifyStateChanged($app, $this->statusService()->stateVersion($app));
    }

    public function notifyStateChanged(string $pluginCode, int $stateVersion): void
    {
        $this->statusService()->notifyStateChanged($pluginCode, $stateVersion);
    }

    private function hostLedger(): DbalPluginRegistry
    {
        return new DbalPluginRegistry($this->connections->host());
    }

    private function statusService(): PluginRuntimeStatusService
    {
        if (!$this->runtimeStatus instanceof PluginRuntimeStatusService) {
            $this->runtimeStatus = new PluginRuntimeStatusService(
                new DbalPluginStore($this->connections->host()),
                $this->invalidationBus,
            );
        }

        return $this->runtimeStatus;
    }
}
