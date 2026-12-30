<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\FileKit;

/** 发行提交串行化、同版本并发配对与中断恢复的确定性回归测试。 */
final class ReleasePublishTest extends TestCase
{
    private string $root = '';
    private string $dir = '';
    private string $publisher = '';
    private string $rollback = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 6);
        $this->publisher = $this->root . '/tools/publish-release.php';
        $this->rollback = $this->root . '/tools/rollback-release.sh';
        $this->dir = FileKit::scratchRoot();
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testSequentialPublishUpdatesPreviousAndPassesRollbackCheck(): void
    {
        $dist = $this->dir . '/dist-seq';
        $firstStage = $this->makeStage('v1.0.0', 'build-v1-a');
        $secondStage = $this->makeStage('v1.1.0', 'build-v11-a');

        $firstResult = $this->runPublisher(['--dist', $dist, '--stage', $firstStage['dir'], '--version', 'v1.0.0']);
        self::assertSame(0, $firstResult['code'], $firstResult['output']);
        self::assertFileDoesNotExist($dist . '/previous');

        $secondResult = $this->runPublisher(['--dist', $dist, '--stage', $secondStage['dir'], '--version', 'v1.1.0']);
        self::assertSame(0, $secondResult['code'], $secondResult['output']);
        self::assertSame("v1.0.0\n", file_get_contents($dist . '/previous'));

        $this->assertDistPaired($dist, 'v1.0.0', $firstStage['archive_sha256'], $firstStage['sbom_sha256'], $firstStage['manifest_sha256']);
        $this->assertDistPaired($dist, 'v1.1.0', $secondStage['archive_sha256'], $secondStage['sbom_sha256'], $secondStage['manifest_sha256']);

        $rb = $this->runRollbackDist($dist);
        self::assertSame(0, $rb['code'], $rb['output']);
        self::assertStringContainsString('版本：v1.0.0', $rb['output']);
    }

    public function testConcurrentSameVersionPublishNeverMixesArchiveAndMetadata(): void
    {
        $dist = $this->dir . '/dist-concurrent';

        // 先发 v1.0.0，建立上一版回退目标
        $v1 = $this->makeStage('v1.0.0', 'baseline-v1');
        $init = $this->runPublisher(['--dist', $dist, '--stage', $v1['dir'], '--version', 'v1.0.0']);
        self::assertSame(0, $init['code'], $init['output']);

        // 同版本 v2.0.0 的 4 次不同构建同时争抢提交
        $builds = [];
        for ($i = 1; $i <= 4; $i++) {
            $builds[$i] = $this->makeStage('v2.0.0', "concurrent-build-{$i}");
        }

        $procs = [];
        foreach ($builds as $i => $stage) {
            $args = [
                PHP_BINARY,
                $this->publisher,
                '--dist',
                $dist,
                '--stage',
                $stage['dir'],
                '--version',
                'v2.0.0',
                '--hold-lock-ms',
                $i <= 2 ? '120' : '40',
            ];
            $procs[$i] = $this->spawnProcess($args);
        }

        foreach ($procs as $i => $proc) {
            $finished = $this->waitProcess($proc);
            self::assertSame(0, $finished['code'], "并发发布进程 #{$i} 失败：{$finished['output']}");
        }

        // 盘上最终的 4 个文件必须严格来自 4 次构建中的某同一次，绝不能混搭
        $publishedArchiveSha = hash_file('sha256', $dist . '/sandadmin-v2.0.0.tar.gz');
        self::assertIsString($publishedArchiveSha);

        $matched = null;
        foreach ($builds as $stage) {
            if ($stage['archive_sha256'] === $publishedArchiveSha) {
                $matched = $stage;
                break;
            }
        }
        self::assertNotNull($matched, '最终归档 sha256 不属于任何一次并发构建');
        $this->assertDistPaired($dist, 'v2.0.0', $matched['archive_sha256'], $matched['sbom_sha256'], $matched['manifest_sha256']);

        // releases.txt 必须完整记录 1 条 v1.0.0 + 4 条 v2.0.0，无行交错
        $lines = file($dist . '/releases.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(5, $lines);
        self::assertSame("v1.0.0\n", file_get_contents($dist . '/previous'));
        self::assertDirectoryDoesNotExist($dist . '/.release-txn');

        $rb = $this->runRollbackDist($dist);
        self::assertSame(0, $rb['code'], $rb['output']);
        self::assertStringContainsString('版本：v1.0.0', $rb['output']);
    }

    public function testInterruptedPublishRestoresPreviousVersionAndKeepsRollbackValid(): void
    {
        $dist = $this->dir . '/dist-interrupt';

        // 先发 v1.0.0，再发 v2.0.0，使 previous 指向 v1.0.0
        $v1Old = $this->makeStage('v1.0.0', 'v1-original');
        $v2 = $this->makeStage('v2.0.0', 'v2-stable');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1Old['dir'], '--version', 'v1.0.0'])['code']);
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v2['dir'], '--version', 'v2.0.0'])['code']);

        $snapshotBefore = $this->snapshotDist($dist, 'v1.0.0');

        $failPoints = [
            'after-archive',
            'after-sbom',
            'after-provenance',
            'after-manifest',
            'after-previous',
            'after-releases',
        ];

        foreach ($failPoints as $point) {
            // 对正在被 previous 指向的 v1.0.0 发起重发并在每一步后注入中断
            $v1Broken = $this->makeStage('v1.0.0', 'v1-interrupted-' . $point);
            $res = $this->runPublisher([
                '--dist',
                $dist,
                '--stage',
                $v1Broken['dir'],
                '--version',
                'v1.0.0',
                '--fail-after',
                $point,
            ]);
            self::assertNotSame(0, $res['code'], "断点 {$point} 必须非零退出");
            self::assertDirectoryDoesNotExist($dist . '/.release-txn', "断点 {$point} 回滚后不得残留事务目录");
            self::assertSame($snapshotBefore, $this->snapshotDist($dist, 'v1.0.0'), "断点 {$point} 后旧版制品或登记未完整恢复");

            // 中断后立即执行回退脚本，校验必须通过
            $rb = $this->runRollbackDist($dist);
            self::assertSame(0, $rb['code'], "断点 {$point} 后 rollback-release.sh 校验失败：{$rb['output']}");
            self::assertStringContainsString($v1Old['archive_sha256'], $rb['output']);
        }
    }

    public function testCrashBeforeRegistrationKeepsRecoverableBackupAndFailsClosedUntilRecovered(): void
    {
        $dist = $this->dir . '/dist-crash';

        $v1Old = $this->makeStage('v1.0.0', 'v1-before-crash');
        $v2 = $this->makeStage('v2.0.0', 'v2-before-crash');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1Old['dir'], '--version', 'v1.0.0'])['code']);
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v2['dir'], '--version', 'v2.0.0'])['code']);
        $snapshotBefore = $this->snapshotDist($dist, 'v1.0.0');

        // 模拟更新校验和登记前被 SIGKILL 强杀（已替换 4 个制品，未更新 releases.txt）
        $v1Crash = $this->makeStage('v1.0.0', 'v1-crashed');
        $crash = $this->runPublisher([
            '--dist',
            $dist,
            '--stage',
            $v1Crash['dir'],
            '--version',
            'v1.0.0',
            '--crash-after',
            'after-manifest',
        ]);
        self::assertSame(137, $crash['code']);
        self::assertFileExists($dist . '/.release-txn/state.json');

        // 强杀残留事务时，rollback-release.sh 必须 fail-closed 拒绝脏状态
        $rbDirty = $this->runRollbackDist($dist);
        self::assertSame(1, $rbDirty['code'], $rbDirty['output']);
        self::assertStringContainsString('未完成的发布事务', $rbDirty['output']);

        // 执行 --recover 后完整还原旧版本，回退校验恢复通过
        $recover = $this->runPublisher(['--recover', '--dist', $dist]);
        self::assertSame(0, $recover['code'], $recover['output']);
        self::assertDirectoryDoesNotExist($dist . '/.release-txn');
        self::assertSame($snapshotBefore, $this->snapshotDist($dist, 'v1.0.0'));

        $rbClean = $this->runRollbackDist($dist);
        self::assertSame(0, $rbClean['code'], $rbClean['output']);
        self::assertStringContainsString($v1Old['archive_sha256'], $rbClean['output']);
    }

    public function testInterruptedRecoveryKeepsBackupsReusableForRetry(): void
    {
        $dist = $this->dir . '/dist-recovery-retry';

        $v1Old = $this->makeStage('v1.0.0', 'v1-before-recovery-retry');
        $v2 = $this->makeStage('v2.0.0', 'v2-before-recovery-retry');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1Old['dir'], '--version', 'v1.0.0'])['code']);
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v2['dir'], '--version', 'v2.0.0'])['code']);
        $snapshotBefore = $this->snapshotDist($dist, 'v1.0.0');

        $v1Crash = $this->makeStage('v1.0.0', 'v1-crash-recovery-retry');
        $crash = $this->runPublisher([
            '--dist',
            $dist,
            '--stage',
            $v1Crash['dir'],
            '--version',
            'v1.0.0',
            '--crash-after',
            'after-manifest',
        ]);
        self::assertSame(137, $crash['code']);

        $backupDir = $dist . '/.release-txn/backup';
        $archiveBackup = $backupDir . '/sandadmin-v1.0.0.tar.gz';
        $archiveBytes = file_get_contents($archiveBackup);
        self::assertIsString($archiveBytes);
        self::assertTrue(unlink($archiveBackup));

        $failed = $this->runPublisher(['--recover', '--dist', $dist]);
        self::assertNotSame(0, $failed['code']);
        self::assertStringContainsString('发行事务备份缺失', $failed['output']);
        self::assertFileExists($dist . '/.release-txn/state.json');
        foreach (['releases.txt', 'previous', 'sandadmin-v1.0.0.release-manifest.json', 'sandadmin-v1.0.0.provenance.json', 'sandadmin-v1.0.0.sbom.json'] as $name) {
            self::assertFileExists($backupDir . '/' . $name, "恢复中断后不得消耗仍可重用的备份：{$name}");
        }

        self::assertNotFalse(file_put_contents($archiveBackup, $archiveBytes));
        $retry = $this->runPublisher(['--recover', '--dist', $dist]);
        self::assertSame(0, $retry['code'], $retry['output']);
        self::assertDirectoryDoesNotExist($dist . '/.release-txn');
        self::assertSame($snapshotBefore, $this->snapshotDist($dist, 'v1.0.0'));
    }

    public function testNextPublishAutoRecoversLeftoverCrashTransaction(): void
    {
        $dist = $this->dir . '/dist-autorecover';

        $v1 = $this->makeStage('v1.0.0', 'v1-base');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1['dir'], '--version', 'v1.0.0'])['code']);

        // 强杀在 v2.0.0 写完 archive 之后
        $v2Crash = $this->makeStage('v2.0.0', 'v2-crash');
        $crash = $this->runPublisher([
            '--dist',
            $dist,
            '--stage',
            $v2Crash['dir'],
            '--version',
            'v2.0.0',
            '--crash-after',
            'after-archive',
        ]);
        self::assertSame(137, $crash['code']);
        self::assertFileExists($dist . '/sandadmin-v2.0.0.tar.gz');

        // 下一次正式发布 v1.1.0 自动先回滚残缺的 v2.0.0，再完成 v1.1.0 提交
        $v11 = $this->makeStage('v1.1.0', 'v11-ok');
        $res = $this->runPublisher(['--dist', $dist, '--stage', $v11['dir'], '--version', 'v1.1.0']);
        self::assertSame(0, $res['code'], $res['output']);
        self::assertFileDoesNotExist($dist . '/sandadmin-v2.0.0.tar.gz');
        $this->assertDistPaired($dist, 'v1.1.0', $v11['archive_sha256'], $v11['sbom_sha256'], $v11['manifest_sha256']);

        $rb = $this->runRollbackDist($dist);
        self::assertSame(0, $rb['code'], $rb['output']);
        self::assertStringContainsString('版本：v1.0.0', $rb['output']);
    }

    public function testConcurrentRollbackCheckWaitsForActivePublishAndPasses(): void
    {
        $dist = $this->dir . '/dist-lock-read';

        $v1 = $this->makeStage('v1.0.0', 'v1-lock');
        $v2 = $this->makeStage('v2.0.0', 'v2-lock');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1['dir'], '--version', 'v1.0.0'])['code']);
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v2['dir'], '--version', 'v2.0.0'])['code']);

        // 持锁重发 v1.0.0 的同时并发运行 rollback-release.sh --dist
        $v1Rebuilt = $this->makeStage('v1.0.0', 'v1-lock-rebuilt');
        $pubProc = $this->spawnProcess([
            PHP_BINARY,
            $this->publisher,
            '--dist',
            $dist,
            '--stage',
            $v1Rebuilt['dir'],
            '--version',
            'v1.0.0',
            '--hold-lock-ms',
            '200',
        ]);
        usleep(50 * 1000);
        $rbProc = $this->spawnProcess(['bash', $this->rollback, '--dist', $dist]);

        $pubRes = $this->waitProcess($pubProc);
        $rbRes = $this->waitProcess($rbProc);
        self::assertSame(0, $pubRes['code'], $pubRes['output']);
        self::assertSame(0, $rbRes['code'], $rbRes['output']);
    }

    public function testMismatchedStageMetadataFailsClosedWithoutTouchingDist(): void
    {
        $dist = $this->dir . '/dist-mismatch';
        $v1 = $this->makeStage('v1.0.0', 'v1-clean');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1['dir'], '--version', 'v1.0.0'])['code']);
        $before = $this->snapshotDist($dist, 'v1.0.0');

        $bad = $this->makeStage('v1.0.0', 'v1-tampered');
        file_put_contents($bad['dir'] . '/sandadmin-v1.0.0.tar.gz', 'tampered-archive-bytes');

        $res = $this->runPublisher(['--dist', $dist, '--stage', $bad['dir'], '--version', 'v1.0.0']);
        self::assertNotSame(0, $res['code']);
        self::assertStringContainsString('provenance 与归档 sha256 不一致', $res['output']);
        self::assertSame($before, $this->snapshotDist($dist, 'v1.0.0'));
    }

    public function testMismatchedStageManifestFailsClosedWithoutTouchingDist(): void
    {
        $dist = $this->dir . '/dist-mismatch-manifest';
        $v1 = $this->makeStage('v1.0.0', 'v1-clean-manifest');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1['dir'], '--version', 'v1.0.0'])['code']);
        $before = $this->snapshotDist($dist, 'v1.0.0');

        // 用同版本另一构建的权威发行清单替换 stage 内清单（package 相同，内容不同）
        $buildA = $this->makeStage('v1.0.0', 'v1-build-a');
        $buildB = $this->makeStage('v1.0.0', 'v1-build-b');
        self::assertTrue(copy(
            $buildB['dir'] . '/sandadmin-v1.0.0.release-manifest.json',
            $buildA['dir'] . '/sandadmin-v1.0.0.release-manifest.json',
        ));

        $res = $this->runPublisher(['--dist', $dist, '--stage', $buildA['dir'], '--version', 'v1.0.0']);
        self::assertNotSame(0, $res['code']);
        self::assertStringContainsString('provenance 与权威发行清单 sha256 不一致', $res['output']);
        self::assertSame($before, $this->snapshotDist($dist, 'v1.0.0'));
    }

    public function testDistWithoutFileLockSupportFailsClosedInsteadOfWaiting(): void
    {
        if (!is_file('/usr/bin/timeout')) {
            self::markTestSkipped('需要 coreutils timeout 防止回归时挂死测试');
        }

        $backendRoot = $this->dir . '/lockless-backend';
        mkdir($backendRoot . '/dist', 0755, true);
        $locklessFixture = $this->dir . '/lockless-wrapper.php';
        $locklessCode = <<<'PHP'
<?php

declare(strict_types=1);

final class SandLocklessStream
{
    /** @var resource|null */
    public $context;
    /** @var resource|null */
    private $fp = null;

    private function localPath(string $path): string
    {
        $parts = parse_url($path);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        $suffix = is_array($parts) ? (string) ($parts['path'] ?? '') : '';

        return '__BACKEND_ROOT__/' . $host . $suffix;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $local = $this->localPath($path);
        $dir = dirname($local);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $fp = fopen($local, $mode);
        if ($fp === false) {
            return false;
        }
        $this->fp = $fp;

        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        if (is_resource($this->fp)) {
            fclose($this->fp);
        }
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags)
    {
        return @stat($this->localPath($path));
    }
}

stream_wrapper_register('sandlockless', SandLocklessStream::class);
PHP;
        $locklessCode = str_replace('__BACKEND_ROOT__', $backendRoot, $locklessCode);
        self::assertNotFalse(file_put_contents($locklessFixture, $locklessCode));

        $proc = $this->spawnProcess([
            '/usr/bin/timeout',
            '5',
            PHP_BINARY,
            '-d',
            'auto_prepend_file=' . $locklessFixture,
            $this->publisher,
            '--dist',
            'sandlockless://dist',
            '--recover',
        ]);
        $res = $this->waitProcess($proc);
        self::assertSame(1, $res['code'], '不支持文件锁时必须立即失败，而不是超时挂住：' . $res['output']);
        self::assertStringContainsString('发行目录不支持文件锁', $res['output']);
    }

    public function testQueuedAndActivePublishCancelOnSigintAndSigtermWithoutCommitting(): void
    {
        if (!function_exists('posix_kill') || !defined('SIGINT') || !defined('SIGTERM')) {
            self::markTestSkipped('需要 POSIX 信号支持');
        }

        $dist = $this->dir . '/dist-signal-cancel';
        $v1 = $this->makeStage('v1.0.0', 'v1-signal-base');
        self::assertSame(0, $this->runPublisher(['--dist', $dist, '--stage', $v1['dir'], '--version', 'v1.0.0'])['code']);
        $before = $this->snapshotDist($dist, 'v1.0.0');

        foreach ([SIGINT => 'sigint', SIGTERM => 'sigterm'] as $signal => $label) {
            // 1. 排队等锁期间收到信号：释放锁前子进程必须已退出，释放锁后也不得提交
            $lockFp = fopen($dist . '/.release.lock', 'c+');
            self::assertIsResource($lockFp);
            self::assertTrue(flock($lockFp, LOCK_EX));

            $queuedStage = $this->makeStage('v1.0.0', 'queued-' . $label);
            $queuedProc = $this->spawnProcess([
                PHP_BINARY,
                $this->publisher,
                '--dist',
                $dist,
                '--stage',
                $queuedStage['dir'],
                '--version',
                'v1.0.0',
            ]);
            usleep(120 * 1000);
            $status = proc_get_status($queuedProc['proc']);
            self::assertTrue($status['running'], "排队进程（{$label}）应正在等待发行锁");
            self::assertTrue(posix_kill($status['pid'], $signal));

            $queuedRes = $this->waitProcess($queuedProc);
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            self::assertNotSame(0, $queuedRes['code'], "排队进程收到 {$label} 后必须非零退出");
            self::assertSame($before, $this->snapshotDist($dist, 'v1.0.0'), "排队取消（{$label}）后正式制品与登记必须保持原状");

            // 2. 持锁提交窗口中收到信号：子进程立即中止回滚，无事务残留
            $activeStage = $this->makeStage('v1.0.0', 'active-' . $label);
            $activeProc = $this->spawnProcess([
                PHP_BINARY,
                $this->publisher,
                '--dist',
                $dist,
                '--stage',
                $activeStage['dir'],
                '--version',
                'v1.0.0',
                '--hold-lock-ms',
                '2000',
            ]);
            // 等到子进程持有排他锁
            $acquired = false;
            $probe = fopen($dist . '/.release.lock', 'c+');
            self::assertIsResource($probe);
            for ($i = 0; $i < 80; ++$i) {
                if (!flock($probe, LOCK_EX | LOCK_NB)) {
                    $acquired = true;
                    break;
                }
                flock($probe, LOCK_UN);
                usleep(25 * 1000);
            }
            fclose($probe);
            self::assertTrue($acquired, "提交进程（{$label}）未在预期时间内获取发行锁");

            $activeStatus = proc_get_status($activeProc['proc']);
            self::assertTrue($activeStatus['running']);
            self::assertTrue(posix_kill($activeStatus['pid'], $signal));

            $activeRes = $this->waitProcess($activeProc);
            self::assertNotSame(0, $activeRes['code'], "提交中收到 {$label} 后必须非零退出");
            self::assertDirectoryDoesNotExist($dist . '/.release-txn');
            self::assertSame($before, $this->snapshotDist($dist, 'v1.0.0'), "提交中取消（{$label}）后正式制品与登记必须保持原状");
        }
    }

    /**
     * @return array{dir: string, archive_sha256: string, sbom_sha256: string, manifest_sha256: string}
     */
    private function makeStage(string $version, string $seed): array
    {
        $stageDir = $this->dir . '/stage-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $version . '-' . $seed . '-' . bin2hex(random_bytes(3)));
        mkdir($stageDir, 0755, true);

        $pkg = 'sandadmin-' . $version;
        $archivePath = $stageDir . '/' . $pkg . '.tar.gz';
        $sbomPath = $stageDir . '/' . $pkg . '.sbom.json';
        $provenancePath = $stageDir . '/' . $pkg . '.provenance.json';
        $manifestPath = $stageDir . '/' . $pkg . '.release-manifest.json';

        file_put_contents($archivePath, "fake-tar-gz-{$version}-{$seed}\n");
        $archiveSha = hash_file('sha256', $archivePath);
        self::assertIsString($archiveSha);

        $sbom = json_encode([
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.5',
            'metadata' => ['component' => ['name' => 'sandadmin', 'version' => $version, 'seed' => $seed]],
            'components' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        self::assertIsString($sbom);
        file_put_contents($sbomPath, $sbom . "\n");
        $sbomSha = hash_file('sha256', $sbomPath);
        self::assertIsString($sbomSha);

        $manifest = json_encode([
            'schema_version' => 1,
            'package' => $pkg,
            'seed' => $seed,
            'files' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        self::assertIsString($manifest);
        file_put_contents($manifestPath, $manifest . "\n");
        $manifestSha = hash_file('sha256', $manifestPath);
        self::assertIsString($manifestSha);

        $provenance = json_encode([
            'builder' => ['id' => 'test/' . $seed],
            'subjects' => [
                ['name' => $pkg . '.tar.gz', 'digest' => ['sha256' => $archiveSha]],
                ['name' => $pkg . '.sbom.json', 'digest' => ['sha256' => $sbomSha]],
                ['name' => $pkg . '.release-manifest.json', 'digest' => ['sha256' => $manifestSha]],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        self::assertIsString($provenance);
        file_put_contents($provenancePath, $provenance . "\n");

        return [
            'dir' => $stageDir,
            'archive_sha256' => $archiveSha,
            'sbom_sha256' => $sbomSha,
            'manifest_sha256' => $manifestSha,
        ];
    }

    private function assertDistPaired(
        string $dist,
        string $version,
        string $expectedArchiveSha,
        string $expectedSbomSha,
        string $expectedManifestSha,
    ): void {
        $pkg = 'sandadmin-' . $version;
        self::assertSame($expectedArchiveSha, hash_file('sha256', $dist . '/' . $pkg . '.tar.gz'));
        self::assertSame($expectedSbomSha, hash_file('sha256', $dist . '/' . $pkg . '.sbom.json'));
        self::assertSame($expectedManifestSha, hash_file('sha256', $dist . '/' . $pkg . '.release-manifest.json'));

        $prov = json_decode((string) file_get_contents($dist . '/' . $pkg . '.provenance.json'), true);
        self::assertIsArray($prov);
        $rawSubjects = $prov['subjects'] ?? null;
        self::assertIsArray($rawSubjects);
        $subjects = [];
        foreach ($rawSubjects as $subject) {
            if (is_array($subject) && is_string($subject['name'] ?? null) && is_array($subject['digest'] ?? null) && is_string($subject['digest']['sha256'] ?? null)) {
                $subjects[$subject['name']] = $subject['digest']['sha256'];
            }
        }
        self::assertSame($expectedArchiveSha, $subjects[$pkg . '.tar.gz'] ?? null);
        self::assertSame($expectedSbomSha, $subjects[$pkg . '.sbom.json'] ?? null);
        self::assertSame($expectedManifestSha, $subjects[$pkg . '.release-manifest.json'] ?? null);

        $manifest = json_decode((string) file_get_contents($dist . '/' . $pkg . '.release-manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertSame($pkg, $manifest['package'] ?? null);

        // releases.txt 对该版本的最后一条登记必须与当前归档 sha256 一致
        $recorded = '';
        foreach (file($dist . '/releases.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (is_array($parts) && ($parts[0] ?? '') === $version && isset($parts[2])) {
                $recorded = $parts[2];
            }
        }
        self::assertSame($expectedArchiveSha, $recorded);
    }

    /** @return array<string, ?string> */
    private function snapshotDist(string $dist, string $version): array
    {
        $pkg = 'sandadmin-' . $version;
        $names = [
            $pkg . '.tar.gz',
            $pkg . '.sbom.json',
            $pkg . '.provenance.json',
            $pkg . '.release-manifest.json',
            'previous',
            'releases.txt',
        ];
        $snap = [];
        foreach ($names as $name) {
            $path = $dist . '/' . $name;
            $snap[$name] = is_file($path) ? (string) file_get_contents($path) : null;
        }

        return $snap;
    }

    /**
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    private function runPublisher(array $args): array
    {
        $proc = $this->spawnProcess(array_merge([PHP_BINARY, $this->publisher], $args));

        return $this->waitProcess($proc);
    }

    /** @return array{code: int, output: string} */
    private function runRollbackDist(string $dist): array
    {
        $proc = $this->spawnProcess(['bash', $this->rollback, '--dist', $dist]);

        return $this->waitProcess($proc);
    }

    /**
     * @param list<string> $cmd
     * @return array{proc: resource, out: resource, err: resource}
     */
    private function spawnProcess(array $cmd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->root);
        self::assertIsResource($proc);
        fclose($pipes[0]);

        return ['proc' => $proc, 'out' => $pipes[1], 'err' => $pipes[2]];
    }

    /**
     * @param array{proc: resource, out: resource, err: resource} $handle
     * @return array{code: int, output: string}
     */
    private function waitProcess(array $handle): array
    {
        $stdout = (string) stream_get_contents($handle['out']);
        $stderr = (string) stream_get_contents($handle['err']);
        fclose($handle['out']);
        fclose($handle['err']);
        $code = proc_close($handle['proc']);

        return ['code' => $code, 'output' => $stdout . $stderr];
    }
}
