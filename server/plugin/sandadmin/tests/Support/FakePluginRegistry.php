<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PluginRegistry;
use Sandadmin\Module\Package\PluginRegistryConflictException;
use Sandadmin\Module\Package\PluginSnapshot;

/** 内存版 PluginRegistry：单元测试用，连 row 状态一起记，方便断言 uninstalled。 */
final class FakePluginRegistry implements PluginRegistry
{
    /** @var array<string, array{name: string, version: string, sha256: string, state: string, desired_state: string, state_version: int, resume_state: ?string}> */
    private array $rows = [];

    private bool $restoreFails = false;

    private bool $beginFails = false;

    private bool $finishFails = false;

    /** 账本记完卸载后立即回调，故障注入用。 */
    public ?\Closure $onUninstall = null;

    /** 读快照时回调：验证快照是否落在迁移锁会话内。 */
    public ?\Closure $onSnapshot = null;

    /** 升级状态写入前回调：验证写动作是否落在迁移锁会话内。 */
    public ?\Closure $onBeginUpgrade = null;

    /** 升级状态写入后回调：制造已写账本、未记步骤的中断现场。 */
    public ?\Closure $afterBeginUpgrade = null;

    /** 升级结案写入前回调：验证写动作是否落在迁移锁会话内。 */
    public ?\Closure $onFinishUpgrade = null;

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

        return $row !== null && in_array($row['state'], ['enabled', 'installed'], true) ? $row['version'] : null;
    }

    public function isExecutable(string $app): bool
    {
        return $this->enabledVersion($app) !== null;
    }

    public function beginUpgrade(string $app, PluginSnapshot $snapshot): void
    {
        $this->onBeginUpgrade?->__invoke();
        if ($this->beginFails) {
            throw new \RuntimeException('注入升级开始故障');
        }
        $resume = self::stableState($snapshot);
        $row = $this->rows[$app] ?? null;
        if ($row === null || $snapshot->stateVersion === null
            || $row['state'] !== $snapshot->state || $row['desired_state'] !== $snapshot->desiredState
            || $row['version'] !== $snapshot->version || $row['sha256'] !== $snapshot->manifestSha256
            || $row['state_version'] !== $snapshot->stateVersion || $row['resume_state'] !== null) {
            throw new PluginRegistryConflictException('插件账本已变更，保留当前状态并等待重新核查：' . $app);
        }
        $row['state'] = 'upgrading';
        $row['resume_state'] = $resume;
        ++$row['state_version'];
        $this->rows[$app] = $row;
        $this->afterBeginUpgrade?->__invoke();
    }

    public function finishUpgrade(string $app, PluginSnapshot $snapshot, string $version, string $manifestSha256): void
    {
        $this->onFinishUpgrade?->__invoke();
        if ($this->finishFails) {
            throw new \RuntimeException('注入升级结案故障');
        }
        $resume = self::stableState($snapshot);
        $row = $this->rows[$app] ?? null;
        if ($row === null) {
            throw new PluginRegistryConflictException('插件账本已变更，保留当前状态并等待重新核查：' . $app);
        }
        $targetMatches = $row['version'] === $version && $row['sha256'] === $manifestSha256;
        if ($row['state'] !== 'upgrading') {
            if ($targetMatches && $row['resume_state'] === null) {
                return;
            }
            throw new PluginRegistryConflictException('插件账本已变更，保留当前状态并等待重新核查：' . $app);
        }
        if (!$targetMatches || $row['resume_state'] !== $resume) {
            throw new PluginRegistryConflictException('插件账本已变更，保留当前状态并等待重新核查：' . $app);
        }
        $row['state'] = $snapshot->state;
        $row['desired_state'] = $snapshot->desiredState;
        $row['resume_state'] = null;
        ++$row['state_version'];
        $this->rows[$app] = $row;
    }

    public function recordInstall(string $app, string $name, string $version, string $manifestSha256): void
    {
        $row = $this->rows[$app] ?? null;
        if ($row === null || $row['state'] === 'uninstalled') {
            $state = 'disabled';
            $desiredState = 'disabled';
            $resumeState = null;
        } else {
            $state = $row['state'];
            $desiredState = $row['desired_state'];
            $resumeState = $row['resume_state'];
        }
        $this->rows[$app] = [
            'name' => $name,
            'version' => $version,
            'sha256' => $manifestSha256,
            'state' => $state,
            'desired_state' => $desiredState,
            'state_version' => ($row['state_version'] ?? 0) + 1,
            'resume_state' => $resumeState,
        ];
    }

    public function recordEnable(string $app, ?int $expectedStateVersion = null): void
    {
        if (($this->rows[$app]['state'] ?? null) === 'disabled'
            && ($expectedStateVersion === null || $this->rows[$app]['state_version'] === $expectedStateVersion)) {
            $this->rows[$app]['state'] = 'enabled';
            $this->rows[$app]['desired_state'] = 'enabled';
            ++$this->rows[$app]['state_version'];
        }
    }

    public function recordDisable(string $app): void
    {
        if (($this->rows[$app]['state'] ?? null) === 'enabled') {
            $this->rows[$app]['state'] = 'disabled';
            $this->rows[$app]['desired_state'] = 'disabled';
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
            $this->rows[$app]['desired_state'] = 'disabled';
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
            $row['desired_state'],
            null,
            $row['state_version'],
            $row['resume_state'],
        );
    }

    public function failRestore(bool $fails = true): void
    {
        $this->restoreFails = $fails;
    }

    public function failBegin(bool $fails = true): void
    {
        $this->beginFails = $fails;
    }

    public function failFinish(bool $fails = true): void
    {
        $this->finishFails = $fails;
    }

    public function restore(string $app, PluginSnapshot $snapshot, ?int $expectedStateVersion = null): void
    {
        if ($this->restoreFails) {
            throw new \RuntimeException('注入账本回写故障');
        }
        if (isset($this->rows[$app])) {
            if ($expectedStateVersion !== null && $this->rows[$app]['state_version'] !== $expectedStateVersion) {
                throw new PluginRegistryConflictException('插件账本已变更，保留当前状态并等待重新核查：' . $app);
            }
            $this->rows[$app] = [
                'name' => $snapshot->name,
                'version' => $snapshot->version,
                'sha256' => $snapshot->manifestSha256,
                'state' => $snapshot->state,
                'desired_state' => $snapshot->desiredState,
                'state_version' => $this->rows[$app]['state_version'] + 1,
                'resume_state' => $snapshot->resumeState,
            ];
        }
    }


    private static function stableState(PluginSnapshot $snapshot): string
    {
        if (in_array($snapshot->state, ['enabled', 'installed'], true) && $snapshot->desiredState === 'enabled') {
            return 'enabled';
        }
        if ($snapshot->state === 'disabled' && $snapshot->desiredState === 'disabled') {
            return 'disabled';
        }
        throw new \RuntimeException('插件升级前状态不是可恢复的稳定态：' . $snapshot->name);
    }

    /** 行的原始状态：七态值或 null（无行），断言用。 */
    public function stateOf(string $app): ?string
    {
        return $this->rows[$app]['state'] ?? null;
    }
}
