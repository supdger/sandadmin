<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 单测权威插件账本：同时实现登记账本与运行状态接口，内存里维护七态快照。
 * 与生产事件表同一口径——快照必须显式绑定装配代次才有执行资格，
 * 不绑定代次的 enabled 快照在签发链里同样 fail-closed。
 */
final class AuthoritativePluginLedger implements PluginRegistry, PluginRuntimeStatusInterface
{
    /** @var array<string, PluginRuntimeSnapshot> */
    private array $snapshots = [];

    private int $globalVersion = 0;

    /** 登记一个 enabled 插件并把权威快照绑定到给定装配代次；代次缺省为空即不具备签发资格。 */
    public function enable(string $code, string $version, string $releaseId = '', int $stateVersion = 1): void
    {
        $this->put(new PluginRuntimeSnapshot($code, 'enabled', $version, $stateVersion, $releaseId));
    }

    /** 停用并单调递增状态版本，模拟权威账本的真实停用语义。 */
    public function disable(string $code): void
    {
        $current = $this->snapshots[$code] ?? null;
        if (!$current instanceof PluginRuntimeSnapshot) {
            return;
        }
        $this->put(new PluginRuntimeSnapshot($code, 'disabled', $current->version, $current->stateVersion + 1, $current->releaseId));
    }

    /** 直接写一份权威快照，供需要精确控制状态/代次的用例。 */
    public function put(PluginRuntimeSnapshot $snapshot): void
    {
        $this->snapshots[$snapshot->code] = $snapshot;
        $this->globalVersion++;
    }

    public function installedVersion(string $app): ?string
    {
        return ($this->snapshots[$app] ?? null)?->installedVersion();
    }

    public function enabledVersion(string $pluginCode): ?string
    {
        return ($this->snapshots[$pluginCode] ?? null)?->enabledVersion();
    }

    public function isExecutable(string $pluginCode): bool
    {
        return ($this->snapshots[$pluginCode] ?? null)?->isExecutable() ?? false;
    }

    public function stateVersion(string $pluginCode): int
    {
        $snapshot = $this->snapshots[$pluginCode] ?? null;

        return $snapshot instanceof PluginRuntimeSnapshot ? $snapshot->stateVersion : 0;
    }

    public function globalStateVersion(): int
    {
        return $this->globalVersion;
    }

    public function runtimeSnapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        return $this->snapshots[$pluginCode] ?? null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $versions = [];
        foreach ($this->snapshots as $code => $snapshot) {
            $version = $snapshot->installedVersion();
            if ($version !== null) {
                $versions[$code] = $version;
            }
        }

        return $versions;
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $current = $this->snapshots[$app] ?? null;
        $this->put(new PluginRuntimeSnapshot(
            $app,
            'enabled',
            $version,
            $current instanceof PluginRuntimeSnapshot ? $current->stateVersion + 1 : 1,
            $current instanceof PluginRuntimeSnapshot ? $current->releaseId : '',
        ));
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        $current = $this->snapshots[$app] ?? null;
        if (!$current instanceof PluginRuntimeSnapshot) {
            return;
        }
        if ($purge) {
            unset($this->snapshots[$app]);
            $this->globalVersion++;

            return;
        }
        $this->put(new PluginRuntimeSnapshot($app, 'uninstalled', null, $current->stateVersion + 1, ''));
    }
}
