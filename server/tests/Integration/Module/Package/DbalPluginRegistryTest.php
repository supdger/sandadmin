<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Plugin\Lifecycle\DbalStateStore;
use Sandadmin\Module\Package\DbalPluginRegistry;

/** CLI 安装账本真实库验收：写账委托 PackageOps 后，安装登记与五态生命周期同事务一致。 */
#[Group('integration')]
final class DbalPluginRegistryTest extends TestCase
{
    private const APP = 'sand-registry';

    private Connection $conn;

    private DbalPluginRegistry $registry;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向真实测试库');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->wipe();
        $this->registry = new DbalPluginRegistry($this->conn);
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->wipe();
            $this->conn->close();
        }
    }

    public function testRecordInstallInsertsInstalledRowAndLifecycle(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', str_repeat('a', 64));

        self::assertSame('0.1.0', $this->registry->installedVersion(self::APP));
        self::assertSame('0.1.0', $this->registry->installedVersions()[self::APP] ?? null);
        self::assertSame('installed', $this->pluginState());
        $record = (new DbalStateStore($this->conn))->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Installed, $record->state);
        self::assertSame('0.1.0', $record->version);
    }

    public function testRecordUninstallSuspendsResidueAndLifecycle(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', str_repeat('c', 64));
        $this->seedResidue();

        $this->registry->recordUninstall(self::APP, false);

        self::assertSame('uninstalled', $this->pluginState());
        self::assertNotNull($this->conn->fetchOne(
            'SELECT uninstall_time FROM sand_system_plugin WHERE code = ?',
            [self::APP],
        ));
        self::assertSame(2, $this->suspendedResidueRows());
        $record = (new DbalStateStore($this->conn))->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Uninstalled, $record->state);
        self::assertNull($record->version);
    }

    public function testRecordInstallResumesResidue(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', str_repeat('c', 64));
        $this->seedResidue();
        $this->registry->recordUninstall(self::APP, false);
        self::assertSame(2, $this->suspendedResidueRows());

        $this->registry->recordInstall(self::APP, 'Hello', '0.2.0', str_repeat('d', 64));

        self::assertSame('installed', $this->pluginState());
        self::assertSame('0.2.0', $this->registry->installedVersion(self::APP));
        self::assertSame(0, $this->suspendedResidueRows());
    }

    public function testRecordUninstallPurgeDeletesRowButKeepsLifecycleFact(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', str_repeat('c', 64));
        $this->seedResidue();

        $this->registry->recordUninstall(self::APP, true);

        self::assertFalse($this->conn->fetchOne(
            'SELECT id FROM sand_system_plugin WHERE code = ?',
            [self::APP],
        ));
        self::assertSame(0, $this->suspendedResidueRows());
        $record = (new DbalStateStore($this->conn))->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Uninstalled, $record->state);
    }

    public function testSuspendFailureRollsBackLedgerRowAndLifecycle(): void
    {
        $this->registry->recordInstall(self::APP, 'Hello', '0.1.0', str_repeat('c', 64));
        $this->seedResidue();
        $dialect = SqlDialect::fromConnection($this->conn);
        $rename = $dialect->isMysql()
            ? 'RENAME TABLE sand_system_plugin_extension TO sand_system_plugin_extension_broken'
            : 'ALTER TABLE sand_system_plugin_extension RENAME TO sand_system_plugin_extension_broken';
        $restore = $dialect->isMysql()
            ? 'RENAME TABLE sand_system_plugin_extension_broken TO sand_system_plugin_extension'
            : 'ALTER TABLE sand_system_plugin_extension_broken RENAME TO sand_system_plugin_extension';
        $this->conn->executeStatement($rename);

        $thrown = false;
        try {
            try {
                $this->registry->recordUninstall(self::APP, false);
            } catch (\Throwable) {
                $thrown = true;
            }
        } finally {
            $this->conn->executeStatement($restore);
        }

        self::assertTrue($thrown, '残留写失败时 recordUninstall 必须抛错');
        self::assertSame('installed', $this->pluginState());
        $record = (new DbalStateStore($this->conn))->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Installed, $record->state);
    }

    private function seedResidue(): void
    {
        $this->conn->executeStatement(
            'INSERT INTO sand_system_schedule (code, plugin_code, enabled, next_run_time)'
            . ' VALUES (?, ?, TRUE, CURRENT_TIMESTAMP)',
            [self::APP . '.tick', self::APP],
        );
        $this->conn->executeStatement(
            'INSERT INTO sand_system_plugin_extension (plugin_code, kind, extension_key, enabled, sort)'
            . ' VALUES (?, ?, ?, TRUE, 0)',
            [self::APP, 'settings_category', 'general'],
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

    private function wipe(): void
    {
        $this->conn->executeStatement('DELETE FROM sand_system_schedule WHERE plugin_code = ?', [self::APP]);
        $this->conn->executeStatement('DELETE FROM sand_system_plugin_extension WHERE plugin_code = ?', [self::APP]);
        $this->conn->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::APP]);
        $this->conn->executeStatement('DELETE FROM sand_system_plugin_lifecycle WHERE plugin_code = ?', [self::APP]);
    }
}
