<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 五态严格转换表。所有跳转显式写死，禁止从 upgrading 旁路启用/停用/卸载；
 * 升级完成后回到进入升级前的稳定态，失败回滚同样回该稳定态。
 */
final class PluginStateMachine
{
    public function install(PluginLifecycleState $state): PluginLifecycleState
    {
        if ($state !== PluginLifecycleState::Uninstalled) {
            $this->reject(PluginLifecycleAction::Install, $state);
        }

        return PluginLifecycleState::Installed;
    }

    public function enable(PluginLifecycleState $state): PluginLifecycleState
    {
        if (!in_array($state, [PluginLifecycleState::Installed, PluginLifecycleState::Disabled], true)) {
            $this->reject(PluginLifecycleAction::Enable, $state);
        }

        return PluginLifecycleState::Enabled;
    }

    public function disable(PluginLifecycleState $state): PluginLifecycleState
    {
        if ($state !== PluginLifecycleState::Enabled) {
            $this->reject(PluginLifecycleAction::Disable, $state);
        }

        return PluginLifecycleState::Disabled;
    }

    public function beginUpgrade(PluginLifecycleState $state): PluginLifecycleState
    {
        if (!in_array($state, [PluginLifecycleState::Installed, PluginLifecycleState::Enabled, PluginLifecycleState::Disabled], true)) {
            $this->reject(PluginLifecycleAction::Upgrade, $state);
        }

        return PluginLifecycleState::Upgrading;
    }

    public function assertUpgrading(PluginLifecycleState $state): void
    {
        if ($state !== PluginLifecycleState::Upgrading) {
            $this->reject(PluginLifecycleAction::Upgrade, $state);
        }
    }

    public function finishUpgrade(
        PluginLifecycleState $state,
        PluginLifecycleState $rollbackState,
    ): PluginLifecycleState {
        if ($state !== PluginLifecycleState::Upgrading || !$this->isStable($rollbackState)) {
            $this->reject(PluginLifecycleAction::Upgrade, $state);
        }

        return $rollbackState;
    }

    public function rollbackUpgrade(
        PluginLifecycleState $state,
        PluginLifecycleState $rollbackState,
    ): PluginLifecycleState {
        if ($state !== PluginLifecycleState::Upgrading || !$this->isStable($rollbackState)) {
            $this->reject(PluginLifecycleAction::Upgrade, $state);
        }

        return $rollbackState;
    }

    public function uninstall(PluginLifecycleState $state): PluginLifecycleState
    {
        if (!in_array($state, [PluginLifecycleState::Installed, PluginLifecycleState::Enabled, PluginLifecycleState::Disabled], true)) {
            $this->reject(PluginLifecycleAction::Uninstall, $state);
        }

        return PluginLifecycleState::Uninstalled;
    }

    private function isStable(PluginLifecycleState $state): bool
    {
        return in_array($state, [PluginLifecycleState::Installed, PluginLifecycleState::Enabled, PluginLifecycleState::Disabled], true);
    }

    private function reject(PluginLifecycleAction $action, PluginLifecycleState $state): never
    {
        throw new PluginLifecycleStateException(
            '插件生命周期不允许从 ' . $state->value . ' 执行 ' . $action->value,
        );
    }
}
