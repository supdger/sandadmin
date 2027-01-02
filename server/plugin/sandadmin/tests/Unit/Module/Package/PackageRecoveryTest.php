<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Module\Package\ContractAssemblyPort;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\MemoryLeasePort;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Module\Package\PluginDatabaseFacts;
use Sandadmin\Tests\Support\FileKit;
use Sandadmin\Tests\Support\NoopMigrationPort;
use Sandadmin\Tests\Support\PackageKit;
use Sandadmin\Tests\Support\PluginLedgerSchema;

/**
 * 安装/升级在账本写入、契约生成、备份清理之后进程中断：recover 之后
 * 运行目录、账本与契约必须属于同一代，恢复不了就保留 journal。
 * 单元套件用 sqlite 账本，集成套件子类在真实 PostgreSQL/MySQL 上复跑。
 */
class PackageRecoveryTest extends TestCase
{
    protected const APP = 'sand-hello';

    private const FRAGMENT = "openapi: 3.1.0\ninfo: {title: recover, version: \"0.2\"}\npaths: {}\n";

    protected Connection $conn;

    private DbalPluginRegistry $registry;

    private MemoryLeasePort $lease;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->conn = $this->ledgerConnection();
        $this->lease = new MemoryLeasePort();
        $this->registry = new DbalPluginRegistry($this->conn, $this->lease);
        $this->dir = FileKit::scratchRoot();
        foreach (['contract', 'server/plugin/sandadmin/config', 'work'] as $sub) {
            self::assertTrue(mkdir($this->dir . '/' . $sub, 0755, true));
        }
        self::assertTrue(copy(PackageKit::repoRoot() . '/contract/openapi.yaml', $this->dir . '/contract/openapi.yaml'));
        file_put_contents($this->dir . '/build-manifest.json', '{"build_kind":"development"}');
    }

    protected function tearDown(): void
    {
        $this->conn->close();
        FileKit::removeTree($this->dir);
    }

    protected function ledgerConnection(): Connection
    {
        return PluginLedgerSchema::open();
    }

    /** @return array<string, array{string, string}> 中断点 => 恢复后应处的版本 */
    public static function interruptions(): array
    {
        return [
            '写入账本后' => ['registered', '0.1.0'],
            '账本已写但步骤未落盘' => ['unmarked', '0.1.0'],
            '生成契约后' => ['collected', '0.1.0'],
            '清理备份后' => ['cleaned', '0.2.0'],
        ];
    }

    #[DataProvider('interruptions')]
    public function testInterruptedUpgradeRecoversToOneGeneration(string $point, string $version): void
    {
        $this->installEnabled();
        $id = $this->interruptUpgrade($point);

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
        $this->assertGeneration($version);
        self::assertTrue($this->registry->isExecutable(self::APP));
        self::assertFileDoesNotExist($this->dir . '/work/' . $id . '.json');
        self::assertSame([], glob($this->dir . '/work/backup-*') ?: []);

        self::assertSame('ok', $this->executor()->recover()['result']);
        $this->assertGeneration($version);
    }

    /** 回归：committed 升级的备份必须留到结案核验通过之后才清。
     * 核验失败时旧版备份是唯一副本，先删再核会让插件永远卡在阻断态。 */
    public function testCommittedUpgradeKeepsBackupUntilCloseVerificationPasses(): void
    {
        $this->installEnabled();
        $snapshot = $this->registry->snapshot(self::APP);
        self::assertNotNull($snapshot);
        $this->registry->beginUpgrade(self::APP, $snapshot);
        $journal = new PackageJournal($this->dir . '/work', $this->pluginRoot(), $this->registry);
        $id = $journal->begin('upgrade', self::APP, 'keep', $this->pluginPath(), $snapshot);
        $backup = $this->dir . '/work/backup-' . self::APP . '-' . $id;
        $journal->mark($id, 'upgrading');
        $journal->mark($id, 'staged');
        $journal->setPaths($id, backup: $backup);
        self::assertTrue(rename($this->pluginPath(), $backup));
        $journal->mark($id, 'backup');
        $this->writePlugin('0.2.0');
        $journal->mark($id, 'placed');
        $this->register('0.2.0');
        $journal->mark($id, 'registered');
        $correct = hash('sha256', (string) file_get_contents($this->pluginPath() . '/manifest.json'));
        // 核验线索错误（譬如中断前落盘的摘要与现场不符）：结案必须失败
        $journal->markRegistered($id, str_repeat('0', 64));
        $journal->mark($id, 'committed');

        $result = $this->executor()->recover();

        self::assertSame('failed', $result['result']);
        self::assertFileExists($this->dir . '/work/' . $id . '.json');
        self::assertFileExists($backup . '/manifest.json', '结案核验没过之前备份必须保留');
        self::assertFalse($this->registry->isExecutable(self::APP));

        // 摘要对上之后重跑恢复：结案通过才清备份，启停按动作前快照恢复
        $file = $this->dir . '/work/' . $id . '.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data['digest'] = $correct;
        file_put_contents($file, json_encode($data));

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
        self::assertFileDoesNotExist($file);
        self::assertDirectoryDoesNotExist($backup);
        self::assertTrue($this->registry->isExecutable(self::APP));
        $this->assertGeneration('0.2.0');
    }

    public function testInterruptedFirstInstallIsRemovedFromDirectoryAndLedger(): void
    {
        $journal = new PackageJournal($this->dir . '/work', $this->pluginRoot(), $this->registry);
        $id = $journal->begin('install', self::APP, 'keep', $this->pluginPath());
        $journal->setPaths($id, staged: $this->dir . '/work/staged-' . $id);
        $journal->mark($id, 'staged');
        $this->writePlugin('0.2.0');
        $this->register('0.2.0');

        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
        self::assertDirectoryDoesNotExist($this->pluginPath());
        self::assertNull($this->registry->installedVersion(self::APP));
        GeneratedIntegrity::assert($this->dir . '/server');
    }

    public function testContractFailureDuringRecoveryKeepsJournalUntilFixed(): void
    {
        $this->installEnabled();
        $id = $this->interruptUpgrade('collected');
        $broken = $this->pluginRoot() . '/sand-broken/contract';
        self::assertTrue(mkdir($broken, 0755, true));
        file_put_contents($broken . '/openapi.yaml', "openapi: 3.1.0\ninfo: {title: bad, version: \"0.1\"}\n"
            . "x-error-catalog:\n  NOT_FOUND: {http_status: 404, summary: 重复声明宿主已登记的码}\npaths: {}\n");

        self::assertSame('failed', $this->executor()->recover()['result']);
        self::assertFileExists($this->dir . '/work/' . $id . '.json');

        FileKit::removeTree($this->pluginRoot() . '/sand-broken');
        $result = $this->executor()->recover();

        self::assertSame('ok', $result['result'], implode("\n", array_merge($result['problems'], $result['notes'])));
        $this->assertGeneration('0.1.0');
        self::assertFileDoesNotExist($this->dir . '/work/' . $id . '.json');
    }

    public function testUpgradeWithoutBackupNeverDeletesTheOnlyRunnableDirectory(): void
    {
        $this->installEnabled();
        // 旧版日志没有提交标记与账本快照：备份已清后不得再删新目录
        $journal = new PackageJournal($this->dir . '/work', $this->pluginRoot(), $this->registry);
        $id = $journal->begin('upgrade', self::APP, 'keep', $this->pluginPath());
        $journal->setPaths($id, backup: $this->dir . '/work/backup-' . self::APP . '-' . $id);
        foreach (['staged', 'backup', 'placed', 'registered'] as $step) {
            $journal->mark($id, $step);
        }
        FileKit::removeTree($this->pluginPath());
        $this->writePlugin('0.2.0');
        $this->register('0.2.0');

        $result = $this->executor()->recover();

        self::assertSame('failed', $result['result']);
        self::assertFileExists($this->pluginPath() . '/manifest.json');
        self::assertSame('0.2.0', $this->registry->installedVersion(self::APP));
        self::assertFileExists($this->dir . '/work/' . $id . '.json');
    }

    public function testEnableAfterInterruptedUninstallRestoresAssemblyToo(): void
    {
        $this->installEnabled('0.2.0');
        $journal = new PackageJournal($this->dir . '/work', $this->pluginRoot(), $this->registry);
        $id = $journal->begin('uninstall', self::APP, 'keep', $this->pluginPath(), $this->registry->snapshot(self::APP));
        $backup = $this->dir . '/work/backup-' . self::APP . '-' . $id;
        $journal->setPaths($id, backup: $backup);
        self::assertTrue(rename($this->pluginPath(), $backup));
        $this->registry->recordUninstall(self::APP, false);
        // 卸载后的装配已发布，提交标记还没落盘进程就中断
        self::assertSame('ok', ContractBuild::collectPlugins($this->dir, $this->pluginRoot())['result']);

        $result = $this->executor()->enable(self::APP);

        self::assertSame('ok', $result['result'], implode("\n", $result['problems']));
        $this->assertGeneration('0.2.0');
        self::assertFileDoesNotExist($this->dir . '/work/' . $id . '.json');
    }

    public function testStaleUpgradeJournalLeavesNewerGenerationAlone(): void
    {
        $this->installEnabled();
        $id = $this->interruptUpgrade('registered');
        // 中断之后账本又被后续操作推进，旧日志不再拥有这个目录
        $this->registry->recordDisable(self::APP);
        $this->registry->recordEnable(self::APP);
        $this->registry->recordDisable(self::APP);

        $result = $this->executor()->recover();

        self::assertSame('failed', $result['result']);
        self::assertFileExists($this->dir . '/work/' . $id . '.json');
        self::assertDirectoryExists($this->dir . '/work/backup-' . self::APP . '-' . $id);
        self::assertSame(
            PackageKit::fixtureManifest(self::APP, ['version' => '0.2.0']),
            (string) file_get_contents($this->pluginPath() . '/manifest.json'),
        );
    }

    private function installEnabled(string $version = '0.1.0'): void
    {
        $this->writePlugin($version);
        $this->register($version);
        $this->registry->recordEnable(self::APP);
        self::assertSame('ok', ContractBuild::collectPlugins($this->dir, $this->pluginRoot())['result']);
    }

    private function interruptUpgrade(string $point): string
    {
        $journal = new PackageJournal($this->dir . '/work', $this->pluginRoot(), $this->registry);
        $id = $journal->begin('upgrade', self::APP, 'keep', $this->pluginPath(), $this->registry->snapshot(self::APP));
        $backup = $this->dir . '/work/backup-' . self::APP . '-' . $id;
        $journal->mark($id, 'staged');
        $journal->setPaths($id, backup: $backup);
        self::assertTrue(rename($this->pluginPath(), $backup));
        $journal->mark($id, 'backup');
        $this->writePlugin('0.2.0');
        $journal->mark($id, 'placed');
        $this->register('0.2.0');
        if ($point === 'unmarked') {
            return $id;
        }
        $journal->mark($id, 'registered');
        if ($point === 'registered') {
            return $id;
        }
        self::assertSame('ok', ContractBuild::collectPlugins($this->dir, $this->pluginRoot())['result']);
        if ($point === 'cleaned') {
            $journal->mark($id, 'committed');
            FileKit::removeTree($backup);
        }

        return $id;
    }

    private function assertGeneration(string $version): void
    {
        $manifest = (string) file_get_contents($this->pluginPath() . '/manifest.json');
        self::assertSame(PackageKit::fixtureManifest(self::APP, ['version' => $version]), $manifest);
        self::assertSame($version, $this->registry->installedVersion(self::APP));
        self::assertSame(hash('sha256', $manifest), $this->registry->snapshot(self::APP)?->manifestSha256);
        // 0.2.0 带契约片段，0.1.0 不带：产物哈希与现有目录必须对得上
        self::assertSame($version === '0.2.0', is_file($this->pluginPath() . '/contract/openapi.yaml'));
        GeneratedIntegrity::assert($this->dir . '/server');
    }

    private function register(string $version): void
    {
        $this->registry->recordInstall(
            self::APP,
            self::APP,
            $version,
            hash('sha256', PackageKit::fixtureManifest(self::APP, ['version' => $version])),
        );
    }

    private function writePlugin(string $version): void
    {
        self::assertTrue(mkdir($this->pluginPath(), 0755, true));
        file_put_contents($this->pluginPath() . '/manifest.json', PackageKit::fixtureManifest(self::APP, ['version' => $version]));
        if ($version === '0.2.0') {
            self::assertTrue(mkdir($this->pluginPath() . '/contract', 0755));
            file_put_contents($this->pluginPath() . '/contract/openapi.yaml', self::FRAGMENT);
        }
    }

    private function executor(): PackageExecutor
    {
        return new PackageExecutor(
            $this->registry,
            $this->dir,
            $this->pluginRoot(),
            $this->dir . '/work',
            PluginDatabaseFacts::of('pgsql', '15.8'),
            $this->dir . '/build-manifest.json',
            leasePort: $this->lease,
            migrationPort: new NoopMigrationPort(),
            assemblyPort: new ContractAssemblyPort(),
        );
    }

    private function pluginRoot(): string
    {
        return $this->dir . '/server/plugin';
    }

    private function pluginPath(): string
    {
        return $this->pluginRoot() . '/' . self::APP;
    }
}
