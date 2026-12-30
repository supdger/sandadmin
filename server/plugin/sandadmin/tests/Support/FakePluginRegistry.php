<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Module\Package\PluginSnapshot;

/** 内存版 PluginRegistry：单元测试用，连 row 状态一起记，方便断言 uninstalled。 */
final class FakePluginRegistry implements PluginRegistry
{
    /** @var array<string, array{name: string, version: string, sha256: string, state: string, state_version: int}> */
    private array $rows = [];

    private bool $restoreFails = false;

    /** 账本记完卸载后立即回调，故障注入用。 */
    public ?\Closure $onUninstall = null;

    /** 读快照时回调：验证快照是否落在迁移锁会话内。 */
    public ?\Closure $onSnapshot = null;

    public function installedVersion(string $app): ?string
    {
        $row = $this->rows[$app] ?? null;

        return $row !== null && $row['state'] !== 'uninstalled' ? $row['version'] : null;
    }

    /** @return array<string, string> */
    public function installedVersions(): array
    {
        $versions = [];
        foreach ($this->rows as $app => $row) {
            if ($row['state'] !== 'uninstalled') {
                $versions[$app] = $row['version'];
            }
        }

        return $versions;
    }

    /** @return list<string> */
    public function occupiedApps(): array
    {
        $apps = array_keys($this->rows);
        sort($apps, SORT_STRING);

        return $apps;
    }

    public function enabledVersion(string $app): ?string
    {
        $row = $this->rows[$app] ?? null;

        return $row !== null && $row['state'] === 'enabled' ? $row['version'] : null;
    }

    public function isExecutable(string $app): bool
    {
        return $this->enabledVersion($app) !== null;
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $state = $this->stateOf($app) ?? 'uninstalled';
        $this->rows[$app] = [
            'name' => $name,
            'version' => $version,
            'sha256' => $manifestSha256,
            'state' => $state === 'uninstalled' ? 'disabled' : $state,
            'state_version' => ($this->rows[$app]['state_version'] ?? 0) + 1,
        ];
    }

    public function recordEnable(string $app, ?int $expectedStateVersion = null): void
    {
        if (($this->rows[$app]['state'] ?? null) === 'disabled'
            && ($expectedStateVersion === null || $this->rows[$app]['state_version'] === $expectedStateVersion)) {
            $this->rows[$app]['state'] = 'enabled';
            ++$this->rows[$app]['state_version'];
        }
    }

    public function recordDisable(string $app): void
    {
        if (($this->rows[$app]['state'] ?? null) === 'enabled') {
            $this->rows[$app]['state'] = 'disabled';
            ++$this->rows[$app]['state_version'];
        }
    }

    public function recordUninstall(string $app, bool $purge): void
    {
        if ($purge) {
            unset($this->rows[$app]);

            return;
        }
        if (isset($this->rows[$app])) {
            $this->rows[$app]['state'] = 'uninstalled';
            ++$this->rows[$app]['state_version'];
        }
        $this->onUninstall?->__invoke();
    }

    public function snapshot(string $app): ?PluginSnapshot
    {
        if ($this->onSnapshot !== null) {
            ($this->onSnapshot)($app);
        }
        $row = $this->rows[$app] ?? null;

        return $row === null ? null : new PluginSnapshot(
            $row['name'],
            $row['version'],
            $row['sha256'],
            $row['state'],
            $row['state'] === 'enabled' ? 'enabled' : 'disabled',
            null,
            $row['state_version'],
        );
    }

    public function failRestore(bool $fails = true): void
    {
        $this->restoreFails = $fails;
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void
    {
        if ($this->restoreFails) {
            throw new \RuntimeException('注入账本回写故障');
        }
        if (isset($this->rows[$app])) {
            if ($expectedStateVersion !== null && $this->rows[$app]['state_version'] !== $expectedStateVersion) {
                throw new \RuntimeException('插件账本已变更，保留当前状态并等待重新核查：' . $app);
            }
            $this->rows[$app] = [
                'name' => $snapshot->name,
                'version' => $snapshot->version,
                'sha256' => $snapshot->manifestSha256,
                'state' => $snapshot->state,
                'state_version' => $this->rows[$app]['state_version'] + 1,
            ];
        }
    }

    /** 行的原始状态：七态值或 null（无行），断言用。 */
    public function stateOf(string $app): ?string
    {
        return $this->rows[$app]['state'] ?? null;
    }
}
