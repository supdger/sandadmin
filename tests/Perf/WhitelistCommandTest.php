<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\WhitelistCommand;
use SandadminPerf\WorkerProcess;

final class WhitelistCommandTest extends TestCase
{
    public function testReloadRejectsPidFileThatDoesNotBindVerifiedMaster(): void
    {
        $root = sys_get_temp_dir() . '/sand-perf-reload-root-' . bin2hex(random_bytes(4));
        mkdir($root . '/runtime', 0775, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/runtime/webman.pid', (string) (getmypid() + 1) . "\n");
        try {
            $fingerprint = WorkerProcess::processFingerprint(getmypid());
            self::assertIsString($fingerprint);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('reload PID 文件没有绑定');
            WhitelistCommand::webmanReload($root, getmypid(), $fingerprint);
        } finally {
            perfRemoveTree($root);
        }
    }

    public function testReloadRejectsMasterIdentityChangeEvenWhenPidMatches(): void
    {
        $root = sys_get_temp_dir() . '/sand-perf-reload-root-' . bin2hex(random_bytes(4));
        mkdir($root . '/runtime', 0775, true);
        file_put_contents($root . '/start.php', "<?php\n");
        file_put_contents($root . '/runtime/webman.pid', (string) getmypid() . "\n");
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('启动身份已变化');
            WhitelistCommand::webmanReload($root, getmypid(), 'sha256:not-the-verified-master');
        } finally {
            perfRemoveTree($root);
        }
    }

    public function testReloadSignalsVerifiedMasterDirectlyWithoutInvokingStartScript(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal') || !defined('SIGUSR2')) {
            self::markTestSkipped('需要 pcntl 与 SIGUSR2 支持');
        }

        $root = sys_get_temp_dir() . '/sand-perf-reload-direct-' . bin2hex(random_bytes(4));
        mkdir($root . '/runtime', 0775, true);
        $readyFile = $root . '/master.ready';
        $signalFile = $root . '/signal.received';
        $startExecutedSentinel = $root . '/start-script-was-executed';
        file_put_contents(
            $root . '/start.php',
            '<?php file_put_contents(' . var_export($startExecutedSentinel, true) . ", 'invoked'); exit(0);\n"
        );
        $masterScript = $root . '/fake-master.php';
        file_put_contents($masterScript, <<<'PHP'
<?php
pcntl_async_signals(true);
$readyFile = $argv[1];
$signalFile = $argv[2];
pcntl_signal(SIGUSR2, static function () use ($signalFile): void {
    file_put_contents($signalFile, (string) getmypid());
    exit(0);
});
pcntl_signal(SIGTERM, static function (): void {
    exit(0);
});
file_put_contents($readyFile, (string) getmypid());
$deadline = microtime(true) + 5.0;
while (microtime(true) < $deadline) {
    usleep(20000);
}
PHP);

        $process = proc_open(
            [PHP_BINARY, $masterScript, $readyFile, $signalFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            $pid = 0;
            for ($i = 0; $i < 50; $i++) {
                if (is_file($readyFile)) {
                    $pid = (int) trim((string) file_get_contents($readyFile));
                    if ($pid > 0) {
                        break;
                    }
                }
                usleep(20000);
            }
            self::assertGreaterThan(0, $pid, '测试 master 进程未就绪');
            file_put_contents($root . '/runtime/webman.pid', $pid . "\n");
            $fingerprint = WorkerProcess::processFingerprint($pid);
            self::assertIsString($fingerprint);

            $result = WhitelistCommand::webmanReload($root, $pid, $fingerprint);
            self::assertSame(0, $result['code'], implode("\n", $result['output']));

            $received = '';
            for ($i = 0; $i < 50; $i++) {
                if (is_file($signalFile)) {
                    $received = trim((string) file_get_contents($signalFile));
                    if ($received !== '') {
                        break;
                    }
                }
                usleep(20000);
            }
            self::assertSame((string) $pid, $received, '已核验 master 进程必须直接收到 SIGUSR2 reload 信号');
            self::assertFileDoesNotExist($startExecutedSentinel, 'reload 禁止重新执行 start.php 子命令去重读 PID 文件');
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($process);
            proc_close($process);
            perfRemoveTree($root);
        }
    }
}
