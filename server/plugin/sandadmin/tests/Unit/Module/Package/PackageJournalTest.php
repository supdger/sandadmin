<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Module\Package\PackageJournal;
use Sandadmin\Tests\Support\FakePluginRegistry;
use Sandadmin\Tests\Support\FileKit;

/** journal 生命周期与中断恢复：按已完成步骤反推文件回滚，卸载快照随 journal 幂等校准账本。 */
final class PackageJournalTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            self::fail('无法创建临时目录');
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testBeginMarkFinishLifecycle(): void
    {
        $journal = new PackageJournal($this->dir . '/work');
        $id = $journal->begin('install', 'sand-hello', 'keep', $this->dir . '/plugin/sand-hello');
        $file = $this->dir . '/work/' . $id . '.json';

        self::assertFileExists($file);
        $journal->setPaths($id, staged: $this->dir . '/work/staged-' . $id);
        $journal->mark($id, 'staged');
        $journal->mark($id, 'placed');
        $raw = file_get_contents($file);
        self::assertIsString($raw);
        $data = json_decode($raw, true);
        self::assertIsArray($data);
        self::assertSame(['staged', 'placed'], $data['steps']);

        $journal->finish($id);
        self::assertFileDoesNotExist($file);
    }

    public function testRecoverInstallRemovesStagedAndPlacedDirs(): void
    {
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $staged = $work . '/staged-x';
        mkdir($staged, 0755, true);
        mkdir($plugin, 0755, true);
        file_put_contents($staged . '/a.txt', 'x');
        file_put_contents($plugin . '/b.txt', 'x');
        $this->writeJournal($work, 'install-1', [
            'kind' => 'install',
            'app' => 'sand-hello',
            'steps' => ['staged', 'placed'],
            'staged' => $staged,
            'backup' => null,
            'plugin' => $plugin,
        ]);

        $notes = (new PackageJournal($work))->recoverPending();

        self::assertNotEmpty($notes);
        self::assertDirectoryDoesNotExist($staged);
        self::assertDirectoryDoesNotExist($plugin);
        self::assertSame([], glob($work . '/*.json') ?: []);
    }

    public function testRecoverUpgradeRestoresBackup(): void
    {
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($plugin, 0755, true);
        mkdir($backup, 0755, true);
        file_put_contents($plugin . '/v.txt', 'new');
        file_put_contents($backup . '/v.txt', 'old');
        $this->writeJournal($work, 'upgrade-1', [
            'kind' => 'upgrade',
            'app' => 'sand-hello',
            'steps' => ['staged', 'backup', 'placed'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        (new PackageJournal($work))->recoverPending();

        self::assertFileExists($plugin . '/v.txt');
        self::assertSame('old', file_get_contents($plugin . '/v.txt'));
        self::assertDirectoryDoesNotExist($backup);
    }

    public function testRecoverUninstallBeforeRegistryRestoresDir(): void
    {
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $this->writeJournal($work, 'uninstall-1', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => ['removed'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        (new PackageJournal($work))->recoverPending();

        self::assertFileExists($plugin . '/v.txt');
        self::assertDirectoryDoesNotExist($backup);
    }

    public function testRecoverUninstallBackupRecordedButNoStepsRestoresDir(): void
    {
        // 进程死在 setPaths 之后、mark 之前：journal 记了 backup 路径、
        // steps 空，backup 目录真实存在 → 账本没卸，目录得挪回去
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-sand-hello-uninstall-1';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $this->writeJournal($work, 'uninstall-1', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => [],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        $notes = (new PackageJournal($work))->recoverPending();

        self::assertFileExists($plugin . '/v.txt');
        self::assertDirectoryDoesNotExist($backup);
        self::assertStringContainsString('恢复插件目录', implode("\n", $notes));
    }

    public function testRecoverUninstallBackupRecordedButNotMovedKeepsPlugin(): void
    {
        // 进程死在 setPaths 之后、rename 之前：backup 只是路径，目录还没挪走
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-sand-hello-uninstall-2';
        mkdir($plugin, 0755, true);
        file_put_contents($plugin . '/v.txt', 'old');
        $this->writeJournal($work, 'uninstall-2', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => [],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        (new PackageJournal($work))->recoverPending();

        self::assertFileExists($plugin . '/v.txt');
    }

    public function testRecoverUpgradeBackupRecordedButNoStepsRestoresOld(): void
    {
        // 升级同样死在 setPaths 之后、mark 之前：旧版已挪走、新版没落位 → 恢复旧版
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-sand-hello-upgrade-1';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $this->writeJournal($work, 'upgrade-1', [
            'kind' => 'upgrade',
            'app' => 'sand-hello',
            'steps' => ['staged'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        (new PackageJournal($work))->recoverPending();

        self::assertFileExists($plugin . '/v.txt');
        self::assertSame('old', file_get_contents($plugin . '/v.txt'));
        self::assertDirectoryDoesNotExist($backup);
    }

    public function testRecoverUninstallAfterRegistryPurgesBackup(): void
    {
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $this->writeJournal($work, 'uninstall-1', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => ['removed', 'committed'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        // 账本已记卸载，恢复只能向前把备份删完，plugin 目录保持缺失
        (new PackageJournal($work))->recoverPending();

        self::assertDirectoryDoesNotExist($backup);
        self::assertDirectoryDoesNotExist($plugin);
    }

    public function testRecoverUninstallRollbackOverridesCommitted(): void
    {
        // 提交标记结果不明后已落盘 rollback：以回滚为准，不许向前删备份
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $this->writeJournal($work, 'uninstall-1', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => ['removed', 'committed', 'rollback'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        (new PackageJournal($work))->recoverPending();

        self::assertFileExists($plugin . '/v.txt');
        self::assertDirectoryDoesNotExist($backup);
    }

    public function testMarkOnMissingJournalThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        (new PackageJournal($this->dir . '/work'))->mark('uninstall-missing', 'committed');
    }

    public function testMalformedJournalIsKeptAndReported(): void
    {
        $work = $this->dir . '/work';
        mkdir($work, 0755, true);
        file_put_contents($work . '/garbage.json', '{broken');

        $notes = (new PackageJournal($work))->recoverPending();

        self::assertFileExists($work . '/garbage.json');
        self::assertStringContainsString('无法解析', implode("\n", $notes));
    }

    public function testRemoveTreeUnlinksSymlinksWithoutFollowing(): void
    {
        // is_dir 跟随符号链接：不先判 is_link 会把指向外部的软链当真目录
        // 递归进去，删掉插件目录外面的内容
        $outside = $this->dir . '/outside';
        mkdir($outside, 0755, true);
        file_put_contents($outside . '/keep.txt', 'stay');
        $tree = $this->dir . '/tree';
        mkdir($tree . '/sub', 0755, true);
        file_put_contents($tree . '/sub/file.txt', 'x');
        self::assertTrue(symlink($outside, $tree . '/dir-link'));
        self::assertTrue(symlink($outside . '/keep.txt', $tree . '/file-link'));
        self::assertTrue(symlink($this->dir . '/missing', $tree . '/dangling'));

        SafeFs::removeTreeGuarded($tree, [$this->dir]);

        self::assertDirectoryDoesNotExist($tree);
        self::assertDirectoryExists($outside);
        self::assertSame('stay', file_get_contents($outside . '/keep.txt'));
    }

    public function testRemoveTreeOnSymlinkOnlyRemovesLink(): void
    {
        $target = $this->dir . '/target';
        mkdir($target, 0755, true);
        file_put_contents($target . '/keep.txt', 'stay');
        $link = $this->dir . '/link';
        self::assertTrue(symlink($target, $link));

        SafeFs::removeTreeGuarded($link, [$this->dir]);

        self::assertFalse(is_link($link));
        self::assertDirectoryExists($target);
        self::assertSame('stay', file_get_contents($target . '/keep.txt'));
    }

    public function testJournalCleanupFailureKeepsEvidenceAndRequiresRecovery(): void
    {
        $work = $this->dir . '/work';
        $journal = new PackageJournal($work);
        $id = $journal->begin('install', 'sand-hello', 'keep', $this->dir . '/plugin/sand-hello');
        chmod($work, 0555);
        // 写失败伴随的 rename 警告是注入本身，不让它污染结果
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $outcome = $journal->rollbackDetailed($id);
        } finally {
            restore_error_handler();
            chmod($work, 0755);
        }

        self::assertSame('retained', $outcome['status']);
        self::assertNotEmpty($outcome['problems']);
        self::assertFileExists($work . '/' . $id . '.json', 'journal 删除失败时必须保留证据');
    }

    public function testLegacyUncommittedUninstallRestoresBackupAndClosesWhenLedgerStillInstalled(): void
    {
        foreach (['disabled', 'enabled'] as $state) {
            $root = $this->dir . '/' . $state;
            $work = $root . '/work';
            $plugin = $root . '/plugin/sand-hello';
            $backup = $work . '/backup-x';
            mkdir($backup, 0755, true);
            file_put_contents($backup . '/v.txt', 'old');
            $registry = new FakePluginRegistry();
            $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
            if ($state === 'enabled') {
                $registry->recordEnable('sand-hello');
            }
            $this->writeJournal($work, 'uninstall-legacy', [
                'kind' => 'uninstall',
                'app' => 'sand-hello',
                'steps' => ['removed'],
                'staged' => null,
                'backup' => $backup,
                'plugin' => $plugin,
            ]);

            $notes = (new PackageJournal($work, $root . '/plugin', $registry))->recoverPending();

            self::assertFileExists($plugin . '/v.txt');
            self::assertDirectoryDoesNotExist($backup);
            self::assertFileDoesNotExist($work . '/uninstall-legacy.json');
            self::assertSame($state, $registry->stateOf('sand-hello'));
            self::assertStringContainsString('按当前账本已装状态收口', implode("\n", $notes));
        }
    }

    public function testLegacyUnregisteredJournalCannotDeleteUnboundRunningDirectory(): void
    {
        // 旧版日志缺少安装身份；即使账本已卸载，也无法证明现有目录属于旧代。
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($backup, 0755, true);
        mkdir($plugin, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        file_put_contents($plugin . '/v.txt', 'bad-recovered');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $registry->recordUninstall('sand-hello', false);
        $this->writeJournal($work, 'uninstall-legacy', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => ['removed', 'unregistered'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        (new PackageJournal($work, $this->dir . '/plugin', $registry))->recoverPending();

        self::assertDirectoryExists($backup);
        self::assertSame('bad-recovered', file_get_contents($plugin . '/v.txt'));
        self::assertFileExists($work . '/uninstall-legacy.json');
    }

    public function testRollbackWithoutSnapshotAndUninstalledLedgerStaysPending(): void
    {
        // 回滚方向没有安装身份与旧快照，不能移动目录或猜测旧启停状态。
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $registry->recordUninstall('sand-hello', false);
        $this->writeJournal($work, 'uninstall-legacy', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => ['removed', 'rollback'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        $notes = (new PackageJournal($work, $this->dir . '/plugin', $registry))->recoverPending();

        self::assertFileDoesNotExist($plugin . '/v.txt');
        self::assertFileExists($backup . '/v.txt');
        self::assertFileExists($work . '/uninstall-legacy.json');
        $text = implode("\n", $notes);
        self::assertStringContainsString('无法确认旧卸载日志的安装代次', $text);
        self::assertStringContainsString('journal 保留待下次恢复', $text);
    }

    public function testLegacyRollbackCannotRestoreBackupOverNewLedgerWithMissingDirectory(): void
    {
        // 稳定账本也可能属于新安装；现役目录丢失不构成恢复旧备份的授权。
        $work = $this->dir . '/work';
        $plugin = $this->dir . '/plugin/sand-hello';
        $backup = $work . '/backup-x';
        mkdir($backup, 0755, true);
        file_put_contents($backup . '/v.txt', 'old');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $this->writeJournal($work, 'uninstall-legacy', [
            'kind' => 'uninstall',
            'app' => 'sand-hello',
            'steps' => ['removed', 'rollback'],
            'staged' => null,
            'backup' => $backup,
            'plugin' => $plugin,
        ]);

        $notes = (new PackageJournal($work, $this->dir . '/plugin', $registry))->recoverPending();

        self::assertFileDoesNotExist($plugin . '/v.txt');
        self::assertFileExists($backup . '/v.txt');
        self::assertFileExists($work . '/uninstall-legacy.json');
        self::assertStringContainsString('无法确认旧卸载日志的安装代次', implode("\n", $notes));
    }

    public function testOldUninstallCannotTouchReinstalledGenerationEvenWhenItsDirectoryIsMissing(): void
    {
        foreach (['committed', 'rollback'] as $step) {
            foreach ([true, false] as $directoryPresent) {
                $root = $this->dir . '/' . $step . ($directoryPresent ? '-present' : '-missing');
                $plugin = $root . '/plugin/sand-hello';
                $work = $root . '/work';
                mkdir($plugin, 0755, true);
                file_put_contents($plugin . '/manifest.json', '{"version":"0.1.0"}');
                $registry = new FakePluginRegistry();
                $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'same-manifest');
                $registry->recordEnable('sand-hello');
                $before = $registry->snapshot('sand-hello');
                self::assertNotNull($before);
                $writer = new PackageJournal($work, $root . '/plugin', $registry);
                $id = $writer->begin('uninstall', 'sand-hello', 'keep', $plugin, $before);
                $backup = $work . '/backup-sand-hello-' . $id;
                $writer->setPaths($id, backup: $backup);
                self::assertTrue(rename($plugin, $backup));
                $registry->recordUninstall('sand-hello', false);
                $writer->mark($id, $step);
                // 相同版本、相同清单仍然是新一次安装；旧 enabled 快照不许覆盖新 disabled 行。
                $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'same-manifest');
                if ($directoryPresent) {
                    mkdir($plugin, 0755, true);
                    file_put_contents($plugin . '/manifest.json', '{"version":"0.1.0"}');
                }
                $current = $registry->snapshot('sand-hello');
                for ($round = 0; $round < 2; $round++) {
                    $writer->recoverPending();
                    self::assertEquals($current, $registry->snapshot('sand-hello'));
                    self::assertSame($directoryPresent, is_dir($plugin));
                    self::assertFileExists($backup . '/manifest.json');
                    self::assertFileExists($work . '/' . $id . '.json');
                    self::assertFalse($registry->isExecutable('sand-hello'));
                }
            }
        }
    }

    public function testCommittedJournalCannotDeleteStillInstalledOriginalGeneration(): void
    {
        $plugin = $this->dir . '/plugin/sand-hello';
        mkdir($plugin, 0755, true);
        file_put_contents($plugin . '/manifest.json', '{}');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $journal = new PackageJournal($this->dir . '/work', $this->dir . '/plugin', $registry);
        $id = $journal->begin('uninstall', 'sand-hello', 'keep', $plugin, $registry->snapshot('sand-hello'));
        $journal->mark($id, 'committed');

        $journal->recoverPending();

        self::assertFileExists($plugin . '/manifest.json');
        self::assertTrue($journal->isPending($id));
        self::assertSame('disabled', $registry->stateOf('sand-hello'));
    }

    public function testCommittedCleanupCanFinishAfterManifestWasAlreadyPurged(): void
    {
        $plugin = $this->dir . '/plugin/sand-hello';
        $work = $this->dir . '/work';
        mkdir($plugin, 0755, true);
        file_put_contents($plugin . '/manifest.json', '{}');
        file_put_contents($plugin . '/left.txt', 'remaining');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $journal = new PackageJournal($work, $this->dir . '/plugin', $registry);
        $id = $journal->begin('uninstall', 'sand-hello', 'keep', $plugin, $registry->snapshot('sand-hello'));
        $backup = $work . '/backup-sand-hello-' . $id;
        $journal->setPaths($id, backup: $backup);
        self::assertTrue(rename($plugin, $backup));
        $registry->recordUninstall('sand-hello', false);
        $journal->mark($id, 'committed');
        self::assertTrue(unlink($backup . '/manifest.json'));

        self::assertSame([], $journal->settleApp('sand-hello'));
        self::assertDirectoryDoesNotExist($backup);
        self::assertFalse($journal->isPending($id));
        self::assertSame('uninstalled', $registry->stateOf('sand-hello'));
    }

    public function testInvalidBoundJournalCannotFallBackToLegacyCleanup(): void
    {
        $plugin = $this->dir . '/plugin/sand-hello';
        $work = $this->dir . '/work';
        mkdir($plugin, 0755, true);
        file_put_contents($plugin . '/manifest.json', '{}');
        $registry = new FakePluginRegistry();
        $registry->recordInstall('sand-hello', 'sand-hello', '0.1.0', 'x');
        $journal = new PackageJournal($work, $this->dir . '/plugin', $registry);
        $id = $journal->begin('uninstall', 'sand-hello', 'keep', $plugin, $registry->snapshot('sand-hello'));
        $backup = $work . '/backup-sand-hello-' . $id;
        $journal->setPaths($id, backup: $backup);
        self::assertTrue(rename($plugin, $backup));
        $registry->recordUninstall('sand-hello', false);
        $journal->mark($id, 'committed');
        $raw = file_get_contents($work . '/' . $id . '.json');
        self::assertIsString($raw);
        $data = json_decode($raw, true);
        self::assertIsArray($data);
        $data['operation_id'] = 'uninstall-other-operation';
        file_put_contents($work . '/' . $id . '.json', json_encode($data, JSON_THROW_ON_ERROR));

        $notes = $journal->recoverPending();

        self::assertFileExists($backup . '/manifest.json');
        self::assertTrue($journal->isPending($id));
        self::assertStringContainsString('操作标识或目录指纹无效', implode("\n", $notes));
    }

    /** @param array<string, mixed> $data */
    private function writeJournal(string $work, string $id, array $data): void
    {
        if (!is_dir($work) && !mkdir($work, 0755, true)) {
            self::fail('无法创建 journal 目录');
        }
        $encoded = json_encode($data);
        self::assertIsString($encoded);
        file_put_contents($work . '/' . $id . '.json', $encoded);
    }
}
