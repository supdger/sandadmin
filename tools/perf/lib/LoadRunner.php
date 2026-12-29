<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

require_once __DIR__ . '/SampleStats.php';
require_once __DIR__ . '/WorkerProcess.php';

/**
 * 轻量 PHP 并发压测器：pcntl fork 出并发 worker；样本以 JSONL 分块落盘，
 * 父进程流式聚合，避免长时间压测把全部请求样本堆进内存。
 */
final class LoadRunner
{
    /**
     * @param \Closure(int,int):list<array<string,mixed>> $iteration
     * @return array<string,mixed>
     */
    public static function run(string $label, int $workers, int $durationSeconds, \Closure $iteration, int $warmupIterations = 1, float $maxRate = 0.0): array
    {
        if ($workers < 1) {
            throw new \InvalidArgumentException('并发数必须大于 0');
        }
        if ($durationSeconds < 1) {
            throw new \InvalidArgumentException('压测时长必须大于 0 秒');
        }
        if ($maxRate < 0.0) {
            throw new \InvalidArgumentException('全局事务速率不能为负数');
        }
        $canFork = function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
        if (!$canFork && $workers > 1) {
            throw new \RuntimeException('当前 PHP 缺少 pcntl，无法执行多并发压测');
        }
        if ($canFork && WorkerProcess::processFingerprint(getmypid()) === null) {
            throw new \RuntimeException('当前系统无法核验进程启动身份，拒绝 fork 压测子进程');
        }
        $runningWorkers = $canFork ? $workers : 1;
        $measureStart = microtime(true) + 0.25;
        $deadline = $measureStart + $durationSeconds;
        $files = [];
        $children = [];
        $throttleFile = null;
        if ($maxRate > 0.0) {
            $throttleFile = tempnam(sys_get_temp_dir(), 'sand-perf-throttle-');
            if (!is_string($throttleFile)) {
                throw new \RuntimeException('无法创建压测限流文件');
            }
        }

        $childrenSettled = true;
        $ownerPid = getmypid();
        register_shutdown_function(static function () use (&$children, &$childrenSettled, &$files, &$throttleFile, $ownerPid): void {
            if (!$childrenSettled && getmypid() === $ownerPid) {
                $childrenSettled = self::terminateAndReapChildren($children);
                if ($childrenSettled) {
                    foreach ($files as $file) {
                        @unlink($file);
                        @unlink($file . '.meta');
                    }
                    if ($throttleFile !== null) {
                        @unlink($throttleFile);
                    }
                }
            }
        });
        $previousSignalHandlers = self::installExitSignalHandlers();

        try {
            for ($worker = 0; $worker < $runningWorkers; $worker++) {
                $file = tempnam(sys_get_temp_dir(), 'sand-perf-load-');
                if (!is_string($file)) {
                    throw new \RuntimeException('无法创建压测临时文件');
                }
                $files[$worker] = $file;
                if (!$canFork) {
                    self::workerLoop($worker, $measureStart, $deadline, $warmupIterations, $iteration, $file, $throttleFile, $maxRate);
                    continue;
                }
                $signalState = self::blockExitSignals();
                $pid = pcntl_fork();
                if ($pid === -1) {
                    self::restoreExitSignals($signalState);
                    throw new \RuntimeException('pcntl_fork 失败');
                }
                if ($pid === 0) {
                    self::restoreExitSignals($signalState);
                    self::workerLoop($worker, $measureStart, $deadline, $warmupIterations, $iteration, $file, $throttleFile, $maxRate);
                    exit(0);
                }
                $fingerprint = WorkerProcess::processFingerprint($pid);
                if ($fingerprint === null) {
                    self::restoreExitSignals($signalState);
                    throw new \RuntimeException('压测子进程启动身份不可核验');
                }
                $children[$pid] = $fingerprint;
                $childrenSettled = false;
                self::restoreExitSignals($signalState);
            }
            foreach (array_keys($children) as $pid) {
                while (true) {
                    $waited = pcntl_waitpid((int) $pid, $status, WNOHANG);
                    if ($waited === (int) $pid || $waited === -1) {
                        unset($children[$pid]);
                        break;
                    }
                    usleep(1000);
                }
            }
            $childrenSettled = $children === [];

            return self::aggregateFiles($label, $files, $measureStart, $runningWorkers, $workers, $canFork);
        } finally {
            self::restoreSignalHandlers($previousSignalHandlers);
            if (!$childrenSettled) {
                $childrenSettled = self::terminateAndReapChildren($children);
            }
            if ($childrenSettled) {
                foreach ($files as $file) {
                    @unlink($file);
                    @unlink($file . '.meta');
                }
                if ($throttleFile !== null) {
                    @unlink($throttleFile);
                }
            }
        }
    }

    /** fork 到登记子进程之间屏蔽退出信号；信号在恢复掩码后统一补派，父进程不会先继续压测。 @return array{mask:list<int>|null,async:bool|null} */
    private static function blockExitSignals(): array
    {
        $signals = [defined('SIGTERM') ? SIGTERM : 15, defined('SIGINT') ? SIGINT : 2];
        if (function_exists('pcntl_sigprocmask') && defined('SIG_BLOCK')) {
            $previousMask = [];
            if (pcntl_sigprocmask(SIG_BLOCK, $signals, $previousMask)) {
                return ['mask' => array_values(array_map('intval', $previousMask)), 'async' => null];
            }
        }
        $async = null;
        if (function_exists('pcntl_async_signals')) {
            $async = pcntl_async_signals();
            pcntl_async_signals(false);
        }

        return ['mask' => null, 'async' => $async];
    }

    /** @param array{mask:list<int>|null,async:bool|null} $state */
    private static function restoreExitSignals(array $state): void
    {
        if (is_array($state['mask'] ?? null) && function_exists('pcntl_sigprocmask') && defined('SIG_SETMASK')) {
            pcntl_sigprocmask(SIG_SETMASK, $state['mask']);
        } elseif (is_bool($state['async'] ?? null) && function_exists('pcntl_async_signals')) {
            pcntl_async_signals((bool) $state['async']);
        }
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }

    /** @return array<int,mixed> */
    private static function installExitSignalHandlers(): array
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return [];
        }
        pcntl_async_signals(true);
        $previous = [];
        foreach ([defined('SIGTERM') ? SIGTERM : 15, defined('SIGINT') ? SIGINT : 2] as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signalNumber): void {
                exit(128 + $signalNumber);
            });
        }

        return $previous;
    }

    /** @param array<int,mixed> $previous */
    private static function restoreSignalHandlers(array $previous): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }
        foreach ($previous as $signal => $handler) {
            pcntl_signal((int) $signal, $handler);
        }
    }

    /** @param array<int,string> $children */
    private static function terminateAndReapChildren(array &$children): bool
    {
        if ($children === []) {
            return true;
        }
        if (!function_exists('posix_kill')) {
            return false;
        }
        foreach ($children as $pid => $fingerprint) {
            if (WorkerProcess::processMatchesFingerprint((int) $pid, $fingerprint)) {
                @posix_kill((int) $pid, defined('SIGTERM') ? SIGTERM : 15);
            }
        }
        $remaining = $children;
        $deadline = microtime(true) + 2.0;
        while ($remaining !== [] && microtime(true) < $deadline) {
            foreach (array_keys($remaining) as $pid) {
                $waited = pcntl_waitpid((int) $pid, $status, WNOHANG);
                if ($waited === (int) $pid || $waited === -1) {
                    unset($remaining[$pid], $children[$pid]);
                }
            }
            if ($remaining !== []) {
                usleep(20000);
            }
        }
        foreach (array_keys($remaining) as $pid) {
            $fingerprint = $remaining[$pid];
            if (WorkerProcess::processMatchesFingerprint((int) $pid, $fingerprint)) {
                @posix_kill((int) $pid, defined('SIGKILL') ? SIGKILL : 9);
            }
            $killDeadline = microtime(true) + 1.0;
            while (microtime(true) < $killDeadline) {
                $waited = pcntl_waitpid((int) $pid, $status, WNOHANG);
                if ($waited === (int) $pid || $waited === -1) {
                    unset($remaining[$pid], $children[$pid]);
                    break;
                }
                usleep(10000);
            }
        }

        return $children === [];
    }

    /**
     * @param array<int,string> $files
     * @return array<string,mixed>
     */
    private static function aggregateFiles(string $label, array $files, float $measureStart, int $runningWorkers, int $requestedWorkers, bool $canFork): array
    {
        $stats = new SampleStats();
        $iterations = 0;
        $workerErrors = [];
        $maxEnd = $measureStart;
        foreach ($files as $worker => $file) {
            $metaRaw = is_file($file . '.meta') ? file_get_contents($file . '.meta') : false;
            $meta = is_string($metaRaw) ? json_decode($metaRaw, true) : null;
            if (!is_array($meta)) {
                $workerErrors[] = 'worker ' . $worker . ' 元数据不可读';
            } else {
                $iterations += (int) ($meta['iterations'] ?? 0);
                $maxEnd = max($maxEnd, (float) ($meta['ended_at'] ?? $measureStart));
            }
            $handle = is_file($file) ? fopen($file, 'rb') : false;
            if (!is_resource($handle)) {
                $workerErrors[] = 'worker ' . $worker . ' 样本不可读';
            } else {
                while (($line = fgets($handle)) !== false) {
                    $sample = json_decode($line, true);
                    if (is_array($sample)) {
                        $stats->add($sample);
                    }
                }
                fclose($handle);
            }
        }

        $elapsed = max(0.001, $maxEnd - $measureStart);
        $summary = $stats->summary($elapsed);
        $summary['label'] = $label;
        $summary['workers'] = $runningWorkers;
        $summary['requested_workers'] = $requestedWorkers;
        $summary['duration_seconds'] = round($elapsed, 3);
        $summary['iterations'] = $iterations;
        $summary['worker_errors'] = $workerErrors;
        $summary['forked'] = $canFork;

        return $summary;
    }

    /** @param \Closure(int,int):list<array<string,mixed>> $iteration */
    private static function workerLoop(int $worker, float $measureStart, float $deadline, int $warmupIterations, \Closure $iteration, string $file, ?string $throttleFile, float $maxRate): void
    {
        for ($warmup = 0; $warmup < $warmupIterations; $warmup++) {
            try {
                $iteration($worker, -1 - $warmup);
            } catch (\Throwable) {
                // 预热失败由正式采样如实暴露。
            }
        }
        while (microtime(true) < $measureStart) {
            usleep(1000);
        }
        $handle = fopen($file, 'wb');
        if (!is_resource($handle)) {
            return;
        }
        $buffer = '';
        $count = 0;
        while (microtime(true) < $deadline) {
            if ($throttleFile !== null && $maxRate > 0.0 && !self::waitThrottleTurn($throttleFile, $maxRate, $deadline)) {
                break;
            }
            try {
                $batch = $iteration($worker, $count);
                foreach ($batch as $sample) {
                    if (!is_array($sample)) {
                        continue;
                    }
                    $sample['worker'] = $worker;
                    $sample['iteration'] = $count;
                    $buffer .= json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
            } catch (\Throwable $error) {
                $buffer .= json_encode([
                    'operation' => 'exception',
                    'ok' => false,
                    'status' => 0,
                    'latency_ms' => 0.0,
                    'error' => $error::class,
                    'worker' => $worker,
                    'iteration' => $count,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            if (strlen($buffer) >= 65536) {
                fwrite($handle, $buffer);
                $buffer = '';
            }
            $count++;
        }
        if ($buffer !== '') {
            fwrite($handle, $buffer);
        }
        fclose($handle);
        $remainingMicroseconds = (int) max(0, ($deadline - microtime(true)) * 1000000);
        if ($remainingMicroseconds > 0) {
            usleep($remainingMicroseconds);
        }
        file_put_contents($file . '.meta', json_encode([
            'iterations' => $count,
            'ended_at' => microtime(true),
        ], JSON_UNESCAPED_SLASHES));
    }

    /** 用文件锁在多个 fork worker 间分配全局事务槽，等待时间不计入业务请求延迟。 */
    private static function waitThrottleTurn(string $file, float $maxRate, float $deadline): bool
    {
        $interval = 1.0 / $maxRate;
        $handle = fopen($file, 'c+');
        if (!is_resource($handle)) {
            return true;
        }
        flock($handle, LOCK_EX);
        $raw = stream_get_contents($handle);
        $now = microtime(true);
        $slot = max($now, is_string($raw) && trim($raw) !== '' ? (float) trim($raw) : 0.0);
        if ($slot >= $deadline) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, (string) ($slot + $interval));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        $sleepMicroseconds = (int) max(0, ($slot - microtime(true)) * 1000000);
        if ($sleepMicroseconds > 0) {
            usleep($sleepMicroseconds);
        }
        return true;
    }

    /**
     * 流式汇总请求样本。latency 直方图按 0.1ms 分桶，长压测不保留逐请求数组。
     *
     * @param list<array<string,mixed>> $samples
     * @return array<string,mixed>
     */
    public static function summarizeSamples(array $samples, float $elapsed): array
    {
        $stats = new SampleStats();
        foreach ($samples as $sample) {
            $stats->add($sample);
        }

        return $stats->summary($elapsed);
    }
}
