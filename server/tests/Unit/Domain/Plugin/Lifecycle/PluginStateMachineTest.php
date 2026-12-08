<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Plugin\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStateException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginStateMachine;

/** 五态严格转换：非法跳转直接拒绝，升级只能回进入前的稳定态。 */
final class PluginStateMachineTest extends TestCase
{
    public function testAllowedTransitionsFollowStrictTable(): void
    {
        $machine = new PluginStateMachine();

        self::assertSame(PluginLifecycleState::Installed, $machine->install(PluginLifecycleState::Uninstalled));
        self::assertSame(PluginLifecycleState::Enabled, $machine->enable(PluginLifecycleState::Installed));
        self::assertSame(PluginLifecycleState::Disabled, $machine->disable(PluginLifecycleState::Enabled));
        self::assertSame(PluginLifecycleState::Enabled, $machine->enable(PluginLifecycleState::Disabled));
        self::assertSame(PluginLifecycleState::Upgrading, $machine->beginUpgrade(PluginLifecycleState::Enabled));
        self::assertSame(
            PluginLifecycleState::Enabled,
            $machine->finishUpgrade(PluginLifecycleState::Upgrading, PluginLifecycleState::Enabled),
        );
        self::assertSame(PluginLifecycleState::Uninstalled, $machine->uninstall(PluginLifecycleState::Disabled));
    }

    public function testEnableFromUninstalledRejected(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->enable(PluginLifecycleState::Uninstalled);
    }

    public function testInstallFromEnabledRejected(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->install(PluginLifecycleState::Enabled);
    }

    public function testDisableFromUpgradingRejected(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->disable(PluginLifecycleState::Upgrading);
    }

    public function testUninstallFromEnabledRejected(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->uninstall(PluginLifecycleState::Enabled);
    }

    public function testUninstallFromUpgradingRejected(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->uninstall(PluginLifecycleState::Upgrading);
    }

    public function testUpgradeCannotFinishIntoUninstalled(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->finishUpgrade(PluginLifecycleState::Upgrading, PluginLifecycleState::Uninstalled);
    }

    public function testUpgradeRollbackRequiresUpgradingState(): void
    {
        $this->expectException(PluginLifecycleStateException::class);

        (new PluginStateMachine())->rollbackUpgrade(PluginLifecycleState::Enabled, PluginLifecycleState::Enabled);
    }
}
