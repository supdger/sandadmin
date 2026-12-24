<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\LoadRunner;

final class LoadRunnerTest extends TestCase
{
    public function testSummarizeSamplesComputesLatencyErrorsAndOperations(): void
    {
        $summary = LoadRunner::summarizeSamples([
            ['operation' => 'ok', 'ok' => true, 'status' => 200, 'latency_ms' => 1.0, 'error' => ''],
            ['operation' => 'ok', 'ok' => true, 'status' => 200, 'latency_ms' => 3.0, 'error' => ''],
            ['operation' => 'bad', 'ok' => false, 'status' => 500, 'latency_ms' => 5.0, 'error' => ''],
            ['operation' => 'down', 'ok' => false, 'status' => 0, 'latency_ms' => 7.0, 'error' => 'connect failed'],
        ], 2.0);

        self::assertSame(4, $summary['requests']);
        self::assertSame(2, $summary['errors']);
        self::assertSame(1, $summary['server_errors']);
        self::assertSame(1, $summary['transport_errors']);
        self::assertSame(2.0, $summary['qps']);
        self::assertSame(7.0, $summary['p95_ms']);
        self::assertSame(7.0, $summary['max_ms']);
        self::assertSame(2, $summary['operations']['ok']['requests']);
        self::assertSame(1, $summary['operations']['bad']['server_errors']);
    }

    public function testRunForksWorkersAndCleansTemporarySampleFiles(): void
    {
        $before = glob(sys_get_temp_dir() . '/sand-perf-load-*') ?: [];
        $result = LoadRunner::run('unit_closure', 2, 1, static function (): array {
            usleep(1000);
            return [[
                'operation' => 'synthetic',
                'ok' => true,
                'status' => 200,
                'latency_ms' => 1.0,
                'error' => '',
            ]];
        }, 0);
        $after = glob(sys_get_temp_dir() . '/sand-perf-load-*') ?: [];

        self::assertSame([], $result['worker_errors']);
        self::assertSame(2, $result['workers']);
        self::assertGreaterThan(0, $result['requests']);
        self::assertSame(0, $result['errors']);
        self::assertSame([], array_values(array_diff($after, $before)));
    }
    public function testRunCanThrottleGlobalIterationsAcrossWorkers(): void
    {
        $before = glob(sys_get_temp_dir() . '/sand-perf-throttle-*') ?: [];
        $result = LoadRunner::run('unit_throttle', 2, 1, static function (): array {
            return [[
                'operation' => 'throttled',
                'ok' => true,
                'status' => 200,
                'latency_ms' => 1.0,
                'error' => '',
            ]];
        }, 0, 2.0);
        $after = glob(sys_get_temp_dir() . '/sand-perf-throttle-*') ?: [];

        self::assertSame([], $result['worker_errors']);
        self::assertGreaterThan(0, $result['requests']);
        self::assertLessThanOrEqual(4, $result['requests']);
        self::assertSame([], array_values(array_diff($after, $before)));
    }

    public function testSignalQueuedWhileMaskedIsDispatchedOnResume(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('posix_kill')) {
            self::markTestSkipped('需要 pcntl 与 posix');
        }
        $previousAsync = pcntl_async_signals();
        $previousHandler = pcntl_signal_get_handler(SIGTERM);
        $received = 0;
        pcntl_signal(SIGTERM, static function () use (&$received): void {
            $received++;
        });
        $state = null;
        try {
            $block = new \ReflectionMethod(LoadRunner::class, 'blockExitSignals');
            $restore = new \ReflectionMethod(LoadRunner::class, 'restoreExitSignals');
            $state = $block->invoke(null);
            posix_kill(getmypid(), SIGTERM);
            $restore->invoke(null, $state);
            $state = null;
            self::assertSame(1, $received);
        } finally {
            if (is_array($state)) {
                (new \ReflectionMethod(LoadRunner::class, 'restoreExitSignals'))->invoke(null, $state);
            }
            pcntl_signal(SIGTERM, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    public function testInterruptedParentReapsForkedChildrenBeforeExit(): void
    {
        $script = sys_get_temp_dir() . '/sand-perf-interrupt-' . bin2hex(random_bytes(4)) . '.php';
        $log = $script . '.log';
        file_put_contents($script, <<<'PHP'
<?php
require_once getenv('SAND_PERF_LIB');
use SandadminPerf\LoadRunner;
LoadRunner::run('interrupt_reap', 2, 30, static function (): array {
    usleep(50000);
    return [['operation' => 'interruptible', 'ok' => true, 'status' => 200, 'latency_ms' => 1.0, 'error' => '']];
}, 0);
PHP);
        $process = proc_open(
            [PHP_BINARY, $script],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            ['SAND_PERF_LIB' => perfRepoRoot() . '/tools/perf/lib/LoadRunner.php', 'PATH' => (string) getenv('PATH')],
        );
        self::assertIsResource($process);
        $children = [];
        $filesBefore = glob(sys_get_temp_dir() . '/sand-perf-load-*') ?: [];
        try {
            $status = proc_get_status($process);
            $parentPid = (int) $status['pid'];
            for ($index = 0; $index < 30; $index++) {
                $raw = (string) shell_exec('ps -axo pid=,ppid= 2>/dev/null');
                $children = [];
                foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
                    if (preg_match('/^\s*(\d+)\s+' . $parentPid . '\s*$/', (string) $line, $match) === 1) {
                        $children[] = (int) $match[1];
                    }
                }
                if (count($children) >= 1) {
                    break;
                }
                usleep(100000);
            }
            self::assertGreaterThanOrEqual(1, count($children), '压测子进程未启动');
            posix_kill($parentPid, SIGTERM);
            proc_close($process);
            $process = null;
            $deadline = microtime(true) + 3.0;
            do {
                $alive = [];
                foreach ($children as $pid) {
                    $state = trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));
                    if ($state !== '') {
                        $alive[] = $pid . ':' . $state;
                    }
                }
                if ($alive === []) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            self::assertSame([], $alive, '父进程中断后子进程仍在运行');
            $filesAfter = glob(sys_get_temp_dir() . '/sand-perf-load-*') ?: [];
            self::assertSame([], array_values(array_diff($filesAfter, $filesBefore)), '父进程中断后压测中间文件未清理');
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach ($children as $pid) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, SIGKILL);
                }
            }
            @unlink($script);
            @unlink($log);
        }
    }
}
