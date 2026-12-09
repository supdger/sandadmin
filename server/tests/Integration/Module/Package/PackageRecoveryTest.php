<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Plugin\Lifecycle\DbalStateStore;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Tests\Support\FileKit;

/**
 * CLI recover 对升级中断现场的真库恢复：文件、安装账本、生命周期账本
 * 必须在同一把插件锁内对齐；包操作已完整落盘但未进 lifecycle commit 的
 * 现场向前收尾，未完成的落盘现场回滚到升级前版本。
 */
final class PackageRecoveryTest extends TestCase
{
    private const APP = 'sand-recover-test';

    private Connection $conn;
    private DbalPluginRegistry $registry;
    private DbalStateStore $store;
    private string $url = '';
    private string $root = '';

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移测试库');
        }
        $this->url = $url;
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->registry = new DbalPluginRegistry($this->conn);
        $this->store = new DbalStateStore($this->conn);
        $this->root = FileKit::scratchRoot();
        if (!mkdir($this->root . '/repo', 0700, true) || !mkdir($this->root . '/trust', 0700, true)) {
            self::fail('无法创建恢复测试目录');
        }
        $this->wipe();
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->wipe();
            $this->conn->close();
        }
        if ($this->root !== '' && is_dir($this->root)) {
            FileKit::removeTree($this->root);
        }
    }

    public function testRecoverBeforeFilePlacementRollsLifecycleBack(): void
    {
        $this->writePlugin('1.0.0');
        $this->registry->recordInstall(self::APP, self::APP, '1.0.0', $this->pluginDigest());
        $this->saveUpgrading();

        [$code, $output] = $this->runRecover();

        self::assertSame(0, $code, $output);
        $record = $this->store->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Enabled, $record->state);
        self::assertSame('1.0.0', $record->version);
        self::assertSame('1.0.0', $this->registry->installedVersion(self::APP));
        self::assertSame('1.0.0', $this->pluginVersion());
    }

    public function testRecoverCompletedPackageOperationMovesLifecycleForward(): void
    {
        $this->writePlugin('2.0.0');
        $this->registry->recordInstall(self::APP, self::APP, '2.0.0', $this->pluginDigest());
        $this->saveUpgrading();

        [$code, $output] = $this->runRecover();

        self::assertSame(0, $code, $output);
        $record = $this->store->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Enabled, $record->state);
        self::assertSame('2.0.0', $record->version);
        self::assertSame('2.0.0', $this->registry->installedVersion(self::APP));
        self::assertSame('2.0.0', $this->pluginVersion());
    }

    public function testRecoverPendingUpgradeJournalRollsFilesRegistryAndLifecycleBack(): void
    {
        $work = $this->root . '/work';
        $plugin = $this->root . '/plugin/' . self::APP;
        $backup = $work . '/backup-' . self::APP . '-upgrade-abc123abc123';
        $this->writePlugin('2.0.0');
        if (!mkdir($backup, 0700, true)) {
            self::fail('无法创建升级备份目录');
        }
        file_put_contents($backup . '/manifest.json', $this->manifest('1.0.0'));
        $journal = [
            'kind' => 'upgrade',
            'app' => self::APP,
            'data_policy' => 'keep',
            'steps' => ['staged', 'backup', 'placed', 'registered'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ];
        file_put_contents($work . '/upgrade-abc123abc123.json', json_encode($journal, JSON_UNESCAPED_SLASHES));
        $this->registry->recordInstall(self::APP, self::APP, '2.0.0', $this->pluginDigest());
        $this->saveUpgrading();

        [$code, $output] = $this->runRecover();

        self::assertSame(0, $code, $output);
        self::assertSame('1.0.0', $this->pluginVersion(), $output);
        self::assertDirectoryDoesNotExist($backup);
        self::assertSame('1.0.0', $this->registry->installedVersion(self::APP));
        $record = $this->store->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Enabled, $record->state);
        self::assertSame('1.0.0', $record->version);
        self::assertSame([], glob($work . '/*.json') ?: []);
    }

    public function testRecoverCompletedUpgradeJournalMovesForwardAndPurgesBackup(): void
    {
        $work = $this->root . '/work';
        $plugin = $this->root . '/plugin/' . self::APP;
        $backup = $work . '/backup-' . self::APP . '-upgrade-def123def123';
        $this->writePlugin('2.0.0');
        if (!mkdir($backup, 0700, true)) {
            self::fail('无法创建升级备份目录');
        }
        file_put_contents($backup . '/manifest.json', $this->manifest('1.0.0'));
        $journal = [
            'kind' => 'upgrade',
            'app' => self::APP,
            'data_policy' => 'keep',
            'steps' => ['staged', 'backup', 'placed', 'registered', 'completed'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ];
        file_put_contents($work . '/upgrade-def123def123.json', json_encode($journal, JSON_UNESCAPED_SLASHES));
        $this->registry->recordInstall(self::APP, self::APP, '2.0.0', $this->pluginDigest());
        $this->saveUpgrading();

        [$code, $output] = $this->runRecover();

        self::assertSame(0, $code, $output);
        self::assertSame('2.0.0', $this->pluginVersion(), $output);
        self::assertDirectoryDoesNotExist($backup);
        self::assertSame('2.0.0', $this->registry->installedVersion(self::APP));
        $record = $this->store->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Enabled, $record->state);
        self::assertSame('2.0.0', $record->version);
        self::assertSame([], glob($work . '/*.json') ?: []);
    }

    public function testRecoverPendingInstallJournalDropsFalseInstalledLifecycle(): void
    {
        $work = $this->root . '/work';
        $plugin = $this->root . '/plugin/' . self::APP;
        $this->writePlugin('1.0.0');
        if (!mkdir($work, 0700, true) && !is_dir($work)) {
            self::fail('无法创建安装 journal 目录');
        }
        $journal = [
            'kind' => 'install',
            'app' => self::APP,
            'data_policy' => 'keep',
            'steps' => ['staged', 'placed', 'registered'],
            'staged' => null,
            'backup' => null,
            'plugin' => $plugin,
        ];
        file_put_contents($work . '/install-abc123abc123.json', json_encode($journal, JSON_UNESCAPED_SLASHES));
        $this->registry->recordInstall(self::APP, self::APP, '1.0.0', $this->pluginDigest());
        $this->store->save(new PluginLifecycleRecord('default', self::APP, PluginLifecycleState::Installed, '1.0.0'));

        [$code, $output] = $this->runRecover();

        self::assertSame(0, $code, $output);
        self::assertDirectoryDoesNotExist($plugin);
        self::assertNull($this->registry->installedVersion(self::APP));
        self::assertNull($this->store->find('default', self::APP));
        self::assertSame([], glob($work . '/*.json') ?: []);
    }

    public function testRepeatedUpgradeJournalRecoveryKeepsRestoredOldVersion(): void
    {
        $work = $this->root . '/work';
        $plugin = $this->root . '/plugin/' . self::APP;
        $backup = $work . '/backup-' . self::APP . '-upgrade-eee123eee123';
        $this->writePlugin('1.0.0');
        if (!mkdir($work, 0700, true) && !is_dir($work)) {
            self::fail('无法创建重复恢复 journal 目录');
        }
        $journal = [
            'kind' => 'upgrade',
            'app' => self::APP,
            'data_policy' => 'keep',
            'steps' => ['staged', 'backup', 'placed', 'registered'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ];
        file_put_contents($work . '/upgrade-eee123eee123.json', json_encode($journal, JSON_UNESCAPED_SLASHES));
        $this->registry->recordInstall(self::APP, self::APP, '1.0.0', $this->pluginDigest());
        $this->store->save(new PluginLifecycleRecord('default', self::APP, PluginLifecycleState::Enabled, '1.0.0'));

        [$code, $output] = $this->runRecover();

        self::assertSame(0, $code, $output);
        self::assertSame('1.0.0', $this->pluginVersion(), $output);
        self::assertSame([], glob($work . '/*.json') ?: []);
    }

    public function testMissingUpgradeBackupKeepsOnlyPluginCopyForManualRecovery(): void
    {
        $work = $this->root . '/work';
        $plugin = $this->root . '/plugin/' . self::APP;
        $backup = $work . '/backup-' . self::APP . '-upgrade-fff123fff123';
        $this->writePlugin('2.0.0');
        if (!mkdir($work, 0700, true) && !is_dir($work)) {
            self::fail('无法创建缺备份恢复 journal 目录');
        }
        $journal = [
            'kind' => 'upgrade',
            'app' => self::APP,
            'data_policy' => 'keep',
            'steps' => ['staged', 'backup', 'placed', 'registered'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ];
        file_put_contents($work . '/upgrade-fff123fff123.json', json_encode($journal, JSON_UNESCAPED_SLASHES));
        $this->registry->recordInstall(self::APP, self::APP, '2.0.0', $this->pluginDigest());
        $this->saveUpgrading();

        [$code, $output] = $this->runRecover();

        self::assertSame(1, $code, $output);
        self::assertSame('2.0.0', $this->pluginVersion(), $output);
        self::assertSame('2.0.0', $this->registry->installedVersion(self::APP));
        self::assertNotEmpty(glob($work . '/*.json') ?: []);
        $record = $this->store->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Upgrading, $record->state);
    }

    public function testMultipleUpgradeJournalsStayForManualRecovery(): void
    {
        $work = $this->root . '/work';
        $plugin = $this->root . '/plugin/' . self::APP;
        $this->writePlugin('2.0.0');
        if (!mkdir($work, 0700, true) && !is_dir($work)) {
            self::fail('无法创建多 journal 恢复目录');
        }
        foreach (['abc123abc123', 'def123def123'] as $id) {
            $journal = [
                'kind' => 'upgrade',
                'app' => self::APP,
                'data_policy' => 'keep',
                'steps' => ['staged', 'backup', 'placed', 'registered'],
                'staged' => null,
                'backup' => $work . '/backup-' . self::APP . '-upgrade-' . $id,
                'plugin' => $plugin,
            ];
            file_put_contents($work . '/upgrade-' . $id . '.json', json_encode($journal, JSON_UNESCAPED_SLASHES));
        }
        $this->registry->recordInstall(self::APP, self::APP, '2.0.0', $this->pluginDigest());
        $this->saveUpgrading();

        [$code, $output] = $this->runRecover();

        self::assertSame(1, $code, $output);
        self::assertSame('2.0.0', $this->pluginVersion(), $output);
        self::assertCount(2, glob($work . '/*.json') ?: [], $output);
        $record = $this->store->find('default', self::APP);
        self::assertNotNull($record);
        self::assertSame(PluginLifecycleState::Upgrading, $record->state);
    }

    private function saveUpgrading(): void
    {
        $this->store->save(new PluginLifecycleRecord(
            'default',
            self::APP,
            PluginLifecycleState::Upgrading,
            '1.0.0',
            '2.0.0',
            PluginLifecycleState::Enabled,
            '1.0.0',
        ));
    }

    /** @return array{int, string} */
    private function runRecover(): array
    {
        $script = dirname(__DIR__, 4) . '/../tools/package-ops';
        $script = realpath($script);
        self::assertIsString($script);
        $command = 'SAND_DB_URL=' . escapeshellarg($this->url)
            . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' recover --repo-root ' . escapeshellarg($this->root . '/repo')
            . ' --plugin-dir ' . escapeshellarg($this->root . '/plugin')
            . ' --work-dir ' . escapeshellarg($this->root . '/work')
            . ' --trust-dir ' . escapeshellarg($this->root . '/trust') . ' 2>&1';
        $output = [];
        $code = 1;
        exec($command, $output, $code);

        return [$code, implode("\n", $output)];
    }

    private function writePlugin(string $version): void
    {
        $directory = $this->root . '/plugin/' . self::APP;
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            self::fail('无法创建插件目录');
        }
        file_put_contents($directory . '/manifest.json', $this->manifest($version));
    }

    private function pluginDigest(): string
    {
        $digest = hash_file('sha256', $this->root . '/plugin/' . self::APP . '/manifest.json');
        if (!is_string($digest)) {
            self::fail('无法读取测试插件摘要');
        }

        return $digest;
    }

    private function pluginVersion(): ?string
    {
        $raw = file_get_contents($this->root . '/plugin/' . self::APP . '/manifest.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $version = is_array($data) ? ($data['version'] ?? null) : null;

        return is_string($version) ? $version : null;
    }

    private function manifest(string $version): string
    {
        $json = json_encode(['app' => self::APP, 'version' => $version], JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            self::fail('无法编码测试插件清单');
        }

        return $json;
    }

    private function wipe(): void
    {
        $this->conn->executeStatement('DELETE FROM sand_system_plugin_lifecycle WHERE plugin_code = ?', [self::APP]);
        $this->conn->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::APP]);
    }
}
