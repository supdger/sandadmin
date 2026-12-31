<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PackageOps;

/**
 * DBAL 账本的启停口径，以及与 PluginResidue 的联动：keep 卸载 suspend
 * 定时任务与扩展位覆盖，独立启用后 resume，purge 只删行；网页通道
 * PackageOps::apply 走同一账本。sqlite 内存库执行真实 SQL；
 * PostgreSQL/MySQL 双库矩阵的端到端用例在 Integration 套件。
 */
final class DbalPluginRegistryTest extends TestCase
{
    private const APP = 'sand-hello';

    private Connection $conn;

    private DbalPluginRegistry $registry;

    protected function setUp(): void
    {
        $this->conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE sand_system_plugin ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' code VARCHAR(64) NOT NULL UNIQUE,'
            . ' name VARCHAR(64) NOT NULL,'
            . ' version VARCHAR(32) NOT NULL,'
            . ' host_constraint VARCHAR(32),'
            . ' manifest_sha256 VARCHAR(64),'
            . ' state VARCHAR(16) NOT NULL,'
            . ' desired_state VARCHAR(16) NOT NULL DEFAULT \'disabled\','
            . ' resume_state VARCHAR(16),'
            . ' state_version INTEGER NOT NULL DEFAULT 1,'
            . ' migration_namespace VARCHAR(64),'
            . ' uninstall_time DATETIME,'
            . ' update_time DATETIME)',
            'CREATE TABLE sand_system_schedule ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' code VARCHAR(128) NOT NULL,'
            . ' plugin_code VARCHAR(64),'
            . ' suspend_time DATETIME,'
            . ' update_time DATETIME)',
            'CREATE TABLE sand_system_plugin_extension ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' plugin_code VARCHAR(64),'
            . ' suspend_time DATETIME,'
            . ' update_time DATETIME)',
        ] as $sql) {
            $this->conn->executeStatement($sql);
        }
        $this->registry = new DbalPluginRegistry($this->conn);
    }

    protected function tearDown(): void
    {
        $this->conn->close();
    }

    public function testRecordInstallInsertsDisabledRow(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', str_repeat('a', 64));

        self::assertSame('0.1.0', $this->registry->installedVersion(self::APP));
        self::assertSame(['sand-hello' => '0.1.0'], $this->registry->installedVersions());
        self::assertSame(['disabled', 'disabled'], $this->states());
        self::assertFalse($this->registry->isExecutable(self::APP));
        self::assertNull($this->registry->enabledVersion(self::APP));
    }

    public function testLegacyInstalledStateRemainsExecutableAndDisableableDuringExpandPhase(): void
    {
        $this->conn->executeStatement(
            'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            [self::APP, 'Hello', '0.1.0', '1.0', str_repeat('a', 64), 'installed'],
        );

        self::assertSame('0.1.0', $this->registry->installedVersion(self::APP));
        self::assertSame('0.1.0', $this->registry->enabledVersion(self::APP));
        self::assertTrue($this->registry->isExecutable(self::APP));

        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        self::assertSame('installed', $snapshot->state);

        $this->registry->recordDisable(self::APP);
        self::assertSame(['disabled', 'disabled'], $this->states());
        self::assertFalse($this->registry->isExecutable(self::APP));
        self::assertNull($this->registry->enabledVersion(self::APP));

        // 卸载后恢复为旧 installed 快照时同样恢复被挂起残留
        $this->seedResidue(self::APP);
        $this->registry->recordUninstall(self::APP, false);
        self::assertSame(2, $this->suspendedResidueRows());
        $this->registry->restore(self::APP, $snapshot);
        self::assertSame('installed', $this->pluginState());
        self::assertTrue($this->registry->isExecutable(self::APP));
        self::assertSame(0, $this->suspendedResidueRows());
    }

    public function testPreviousReleaseQuerySeesEnabledPluginsOnly(): void
    {
        // 免 down 切回上一版制品时，它只用 state = 'installed' 判定可执行
        $previousRelease = fn (): array => $this->conn->fetchFirstColumn(
            "SELECT code FROM sand_system_plugin WHERE state = 'installed' ORDER BY code",
        );
        $this->registry->recordInstall('sand-on', 'On', '0.1.0', str_repeat('a', 64));
        $this->registry->recordInstall('sand-off', 'Off', '0.1.0', str_repeat('b', 64));
        $this->registry->recordEnable('sand-on');
        $this->registry->recordEnable('sand-off');
        $this->registry->recordDisable('sand-off');

        self::assertSame(['sand-on'], $previousRelease());

        $this->registry->recordInstall('sand-on', 'On', '0.2.0', str_repeat('c', 64));
        self::assertSame(['sand-on'], $previousRelease(), '升级不得让启用插件对上一版下线');
    }

    public function testRecordUninstallSuspendsResidue(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', 'x');
        $this->seedResidue(self::APP);

        $this->registry->recordUninstall(self::APP, false);

        self::assertSame('uninstalled', $this->pluginState());
        self::assertNotNull($this->conn->fetchOne(
            'SELECT uninstall_time FROM sand_system_plugin WHERE code = ?',
            [self::APP],
        ));
        self::assertSame(2, $this->suspendedResidueRows());
    }

    public function testReinstallKeepsResidueSuspendedUntilEnable(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', 'x');
        $this->seedResidue(self::APP);
        $this->registry->recordUninstall(self::APP, false);
        self::assertSame(2, $this->suspendedResidueRows());

        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');

        self::assertSame(['disabled', 'disabled'], $this->states());
        self::assertSame('0.2.0', $this->registry->installedVersion(self::APP));
        self::assertSame(2, $this->suspendedResidueRows());
        self::assertFalse($this->registry->isExecutable(self::APP));

        $this->registry->recordEnable(self::APP);

        self::assertSame(['installed', 'enabled'], $this->states());
        self::assertSame(0, $this->suspendedResidueRows());
    }

    public function testDisableStopsExecutionButKeepsInstalledPresence(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', 'x');
        $this->registry->recordEnable(self::APP);

        $this->registry->recordDisable(self::APP);

        self::assertSame('disabled', $this->pluginState());
        self::assertSame('0.1.0', $this->registry->installedVersion(self::APP));
        self::assertNull($this->registry->enabledVersion(self::APP));
        self::assertFalse($this->registry->isExecutable(self::APP));

        $this->registry->recordEnable(self::APP);
        self::assertSame('0.1.0', $this->registry->enabledVersion(self::APP));
        self::assertTrue($this->registry->isExecutable(self::APP));
    }

    public function testRecordUninstallPurgeDeletesRow(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', 'x');
        $this->seedResidue(self::APP);

        $this->registry->recordUninstall(self::APP, true);

        self::assertFalse($this->conn->fetchOne(
            'SELECT id FROM sand_system_plugin WHERE code = ?',
            [self::APP],
        ));
        // purge 不 suspend：真实 schema 靠级联删除残留行
        self::assertSame(0, $this->suspendedResidueRows());
    }

    public function testSuspendFailureRollsBackLedgerRow(): void
    {
        // 账本行与残留 suspend 同一事务：残留写失败时行不能停在 uninstalled
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', 'x');
        $this->conn->executeStatement('DROP TABLE sand_system_plugin_extension');

        $thrown = false;
        try {
            $this->registry->recordUninstall(self::APP, false);
        } catch (\Throwable) {
            $thrown = true;
        }

        self::assertTrue($thrown, 'recordUninstall 应当在残留表缺失时抛错');
        self::assertSame('disabled', $this->pluginState());
    }

    /** @return iterable<string, array{string}> */
    public static function stableStates(): iterable
    {
        yield 'disabled' => ['disabled'];
        yield 'enabled' => ['enabled'];
    }

    #[DataProvider('stableStates')]
    public function testUpgradeKeepsStateAndResidue(string $state): void
    {
        $this->installAs($state);
        $this->seedResidue(self::APP);
        $this->conn->executeStatement("UPDATE sand_system_schedule SET suspend_time = '2026-01-01 00:00:00'");
        $before = $this->stateVersion();

        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');

        self::assertSame('0.2.0', $this->registry->installedVersion(self::APP));
        // 启用态按上一版制品可识别的 installed 落库
        self::assertSame([$state === 'enabled' ? 'installed' : $state, $state], $this->states());
        self::assertSame($state === 'enabled', $this->registry->isExecutable(self::APP));
        self::assertSame($before + 1, $this->stateVersion());
        self::assertSame(1, $this->suspendedResidueRows(), '升级不得顺手恢复已停用的任务');
    }

    public function testUpgradeKeepsBrokenPluginBlocked(): void
    {
        $this->installAs('enabled');
        $this->conn->executeStatement("UPDATE sand_system_plugin SET state = 'broken'");

        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');
        $this->registry->recordEnable(self::APP);

        self::assertSame(['broken', 'enabled'], $this->states());
        self::assertFalse($this->registry->isExecutable(self::APP));
    }

    #[DataProvider('stableStates')]
    public function testRestoreAfterFailedUpgradeKeepsState(string $state): void
    {
        $this->installAs($state);
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->recordInstall(self::APP, 'Renamed', '0.2.0', 'y');

        $this->registry->restore(self::APP, $snapshot);

        // 启用态按上一版制品可识别的 installed 落库
        self::assertSame([$state === 'enabled' ? 'installed' : $state, $state], $this->states());
        self::assertSame(
            ['name' => 'Hello', 'version' => '0.1.0', 'manifest_sha256' => 'x'],
            $this->conn->fetchAssociative('SELECT name, version, manifest_sha256 FROM sand_system_plugin'),
        );
    }

    #[DataProvider('stableStates')]
    public function testRestoreAfterFailedUninstallKeepsState(string $state): void
    {
        $this->installAs($state);
        $this->seedResidue(self::APP);
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->recordUninstall(self::APP, false);

        $this->registry->restore(self::APP, $snapshot);

        // 启用态按上一版制品可识别的 installed 落库
        self::assertSame([$state === 'enabled' ? 'installed' : $state, $state], $this->states());
        self::assertSame($state === 'enabled' ? 0 : 2, $this->suspendedResidueRows());
        self::assertNull($this->conn->fetchOne('SELECT uninstall_time FROM sand_system_plugin'));
    }

    public function testRestoreAfterFailedReinstallStaysUninstalled(): void
    {
        $this->installAs('enabled');
        $this->seedResidue(self::APP);
        $this->registry->recordUninstall(self::APP, false);
        $uninstallTime = $this->conn->fetchOne('SELECT uninstall_time FROM sand_system_plugin');
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');

        $this->registry->restore(self::APP, $snapshot);

        self::assertSame(['uninstalled', 'disabled'], $this->states());
        self::assertSame(2, $this->suspendedResidueRows());
        self::assertSame($uninstallTime, $this->conn->fetchOne('SELECT uninstall_time FROM sand_system_plugin'));
    }

    public function testFailedUninstallOfReinstalledPluginKeepsResidueSuspended(): void
    {
        $this->installAs('enabled');
        $this->seedResidue(self::APP);
        $this->registry->recordUninstall(self::APP, false);
        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->recordUninstall(self::APP, false);

        $this->registry->restore(self::APP, $snapshot);

        self::assertSame(['disabled', 'disabled'], $this->states());
        self::assertSame(2, $this->suspendedResidueRows());
        self::assertFalse($this->registry->isExecutable(self::APP));
        $this->registry->recordEnable(self::APP);
        self::assertSame(0, $this->suspendedResidueRows());
    }

    public function testEnableAndDisableIgnoreUninstalledPlugin(): void
    {
        $this->installAs('enabled');
        $this->registry->recordUninstall(self::APP, false);

        $this->registry->recordEnable(self::APP);
        $this->registry->recordDisable(self::APP);

        self::assertSame(['uninstalled', 'disabled'], $this->states());
    }

    public function testWebInstallRemainsDisabledUntilExplicitEnable(): void
    {
        $this->applyWeb('plugin_install', 'flow', '1.0.0');
        self::assertSame(['disabled', 'disabled'], $this->states('flow'));
        self::assertFalse($this->registry->isExecutable('flow'));

        $this->registry->recordEnable('flow');
        self::assertTrue($this->registry->isExecutable('flow'));
        $this->registry->recordDisable('flow');
        self::assertFalse($this->registry->isExecutable('flow'));
    }

    #[DataProvider('stableStates')]
    public function testUpgradeWindowBlocksExecutionAndFinishRestoresExactState(string $state): void
    {
        $this->installAs($state);
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        self::assertNotNull($snapshot->stateVersion);
        $before = $snapshot->stateVersion;

        $this->registry->beginUpgrade(self::APP, $snapshot);

        self::assertSame('upgrading', $this->pluginState());
        self::assertSame($state, $this->conn->fetchOne('SELECT resume_state FROM sand_system_plugin WHERE code = ?', [self::APP]));
        self::assertFalse($this->registry->isExecutable(self::APP));
        self::assertNull($this->registry->enabledVersion(self::APP));
        $this->registry->recordEnable(self::APP);
        $this->registry->recordDisable(self::APP);
        self::assertSame('upgrading', $this->pluginState(), '启停写不得穿过 upgrading 阻断态');

        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');
        self::assertFalse($this->registry->isExecutable(self::APP));
        $this->registry->finishUpgrade(self::APP, $snapshot, '0.2.0', 'y');

        self::assertSame([$state === 'enabled' ? 'installed' : 'disabled', $state], $this->states());
        self::assertSame($state === 'enabled', $this->registry->isExecutable(self::APP));
        self::assertNull($this->conn->fetchOne('SELECT resume_state FROM sand_system_plugin WHERE code = ?', [self::APP]));
        self::assertSame($before + 3, $this->stateVersion());

        $this->registry->finishUpgrade(self::APP, $snapshot, '0.2.0', 'y');
        self::assertSame($before + 3, $this->stateVersion(), '恢复重试必须幂等，不重复推进账本代次');
    }

    /** 回归：Expand 期旧行（0045 加列默认值 desired=disabled）必须能升级。
     * 旧两态没有插件级停用动作，legacy_plugin_state_to_enabled 回填的权威口径
     * 是旧 installed 一律按 enabled；回填要等 Contract 版本，期间升级不得卡死。 */
    public function testLegacyInstalledRowWithDefaultDesiredStateUpgradesAsEnabled(): void
    {
        $this->conn->executeStatement(
            'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            [self::APP, 'Hello', '0.1.0', '1.0', str_repeat('a', 64), 'installed'],
        );
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        self::assertSame(['installed', 'disabled'], $this->states());

        $this->registry->beginUpgrade(self::APP, $snapshot);

        self::assertSame('upgrading', $this->pluginState());
        self::assertSame('enabled', $this->conn->fetchOne('SELECT resume_state FROM sand_system_plugin WHERE code = ?', [self::APP]));

        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');
        $this->registry->finishUpgrade(self::APP, $snapshot, '0.2.0', 'y');

        self::assertSame(['installed', 'disabled'], $this->states(), '升级不得改写旧行启停口径，留给回填脚本收口');
        self::assertTrue($this->registry->isExecutable(self::APP));
    }

    public function testBeginUpgradeRejectsChangedGenerationWithoutTouchingLedger(): void
    {
        $this->installAs('disabled');
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->recordEnable(self::APP);

        try {
            $this->registry->beginUpgrade(self::APP, $snapshot);
            self::fail('旧快照不得把更新后的账本切进 upgrading');
        } catch (\RuntimeException) {
            self::assertSame(['installed', 'enabled'], $this->states());
            self::assertTrue($this->registry->isExecutable(self::APP));
        }
    }

    public function testFinishUpgradeRejectsWrongTargetAndCanBeRetried(): void
    {
        $this->installAs('enabled');
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->beginUpgrade(self::APP, $snapshot);
        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');

        try {
            $this->registry->finishUpgrade(self::APP, $snapshot, '0.2.0', 'z');
            self::fail('目标摘要不一致不得恢复启用态');
        } catch (\RuntimeException) {
            self::assertSame('upgrading', $this->pluginState());
            self::assertFalse($this->registry->isExecutable(self::APP));
        }

        $this->registry->finishUpgrade(self::APP, $snapshot, '0.2.0', 'y');
        self::assertSame(['installed', 'enabled'], $this->states());
        self::assertTrue($this->registry->isExecutable(self::APP));
    }

    #[DataProvider('stableStates')]
    public function testWebUpgradesKeepState(string $state): void
    {
        foreach (['plugin_upgrade', 'plugin_upgrade_batch'] as $kind) {
            $this->conn->executeStatement('DELETE FROM sand_system_plugin');
            $this->applyWeb('plugin_install', 'flow', '1.0.0');
            if ($state === 'enabled') {
                $this->registry->recordEnable('flow');
            }

            $this->applyWeb($kind, $kind === 'plugin_upgrade' ? 'flow' : '*', '1.1.0');

            self::assertSame('1.1.0', $this->registry->installedVersion('flow'), $kind);
            self::assertSame([$state === 'enabled' ? 'installed' : $state, $state], $this->states('flow'), $kind);
        }
    }

    public function testEnableFailureRollsBackAndCanBeRetried(): void
    {
        $this->installAs('disabled');
        $this->seedResidue(self::APP);
        $this->conn->executeStatement("UPDATE sand_system_schedule SET suspend_time = '2026-01-01 00:00:00'");
        $before = $this->stateVersion();
        $this->conn->executeStatement('ALTER TABLE sand_system_plugin_extension RENAME TO unavailable_extension');
        try {
            $this->registry->recordEnable(self::APP);
            self::fail('残留恢复失败必须中止启用');
        } catch (\Doctrine\DBAL\Exception) {
            self::assertSame(['disabled', 'disabled'], $this->states());
            self::assertSame($before, $this->stateVersion());
            self::assertFalse($this->registry->isExecutable(self::APP));
        }
        $this->conn->executeStatement('ALTER TABLE unavailable_extension RENAME TO sand_system_plugin_extension');

        $this->registry->recordEnable(self::APP);

        self::assertSame(['installed', 'enabled'], $this->states());
        self::assertSame($before + 1, $this->stateVersion());
        self::assertSame(0, $this->suspendedResidueRows());
    }

    public function testEnableRejectsChangedGeneration(): void
    {
        $this->installAs('disabled');
        $before = $this->stateVersion();
        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');

        $this->registry->recordEnable(self::APP, $before);

        self::assertSame(['disabled', 'disabled'], $this->states());
        self::assertFalse($this->registry->isExecutable(self::APP));
        self::assertSame($before + 1, $this->stateVersion());
        $this->registry->recordEnable(self::APP, $before + 1);
        self::assertSame('0.2.0', $this->registry->enabledVersion(self::APP));
    }

    public function testRestoreRejectsChangedGeneration(): void
    {
        $this->installAs('disabled');
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        self::assertSame(1, $snapshot->stateVersion);
        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', 'y');
        $expected = $this->stateVersion();
        $this->registry->recordEnable(self::APP);
        try {
            $this->registry->restore(self::APP, $snapshot, $expected);
            self::fail('旧代次恢复不得覆盖更新的账本');
        } catch (\RuntimeException) {
            self::assertSame('0.2.0', $this->registry->enabledVersion(self::APP));
            self::assertSame($expected + 1, $this->stateVersion());
        }
    }

    private function applyWeb(string $kind, string $code, string $version): void
    {
        (new \ReflectionMethod(PackageOps::class, 'apply'))->invoke(
            new PackageOps($this->conn),
            ['kind' => $kind, 'target_code' => $code, 'to_version' => $version],
        );
    }

    private function installAs(string $state): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', 'x');
        if ($state === 'enabled') {
            $this->registry->recordEnable(self::APP);
        }
        // 启用态按上一版制品可识别的 installed 落库
        self::assertSame([$state === 'enabled' ? 'installed' : $state, $state], $this->states());
    }

    /** @return array{mixed, mixed} */
    private function states(string $app = self::APP): array
    {
        $row = $this->conn->fetchAssociative('SELECT state, desired_state FROM sand_system_plugin WHERE code = ?', [$app]);
        self::assertIsArray($row);

        return [$row['state'], $row['desired_state']];
    }

    private function stateVersion(): int
    {
        $version = $this->conn->fetchOne('SELECT state_version FROM sand_system_plugin WHERE code = ?', [self::APP]);

        return is_numeric($version) ? (int) $version : -1;
    }

    private function seedResidue(string $app): void
    {
        $this->conn->executeStatement(
            'INSERT INTO sand_system_schedule (code, plugin_code) VALUES (?, ?)',
            [$app . '.tick', $app],
        );
        $this->conn->executeStatement(
            'INSERT INTO sand_system_plugin_extension (plugin_code) VALUES (?)',
            [$app],
        );
    }

    private function pluginState(): ?string
    {
        $state = $this->conn->fetchOne(
            'SELECT state FROM sand_system_plugin WHERE code = ?',
            [self::APP],
        );

        return is_string($state) ? $state : null;
    }

    private function suspendedResidueRows(): int
    {
        $count = $this->conn->fetchOne(
            'SELECT (SELECT COUNT(*) FROM sand_system_schedule WHERE plugin_code = ? AND suspend_time IS NOT NULL)'
            . ' + (SELECT COUNT(*) FROM sand_system_plugin_extension WHERE plugin_code = ? AND suspend_time IS NOT NULL)',
            [self::APP, self::APP],
        );

        return is_numeric($count) ? (int) $count : -1;
    }
}
