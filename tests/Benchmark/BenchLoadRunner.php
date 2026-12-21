<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminBench;

/** 轻量 PHP 并发压测器：pcntl 可用时按 worker fork，不可用退回单 worker，避免依赖外部压测组件。 */
final class BenchLoadRunner
{
    /**
     * @param \Closure(int,int):list<array<string,mixed>> $iteration
     * @return array<string,mixed>
     */
    public static function run(string $label, int $workers, int $durationSeconds, \Closure $iteration, int $warmupIterations = 1): array
    {
        $workers = max(1, $workers);
        $durationSeconds = max(1, $durationSeconds);
        $canFork = function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
        $runningWorkers = $canFork ? $workers : 1;
        $measureStart = microtime(true) + 0.25;
        $deadline = $measureStart + $durationSeconds;
        $files = [];
        $children = [];

        for ($worker = 0; $worker < $runningWorkers; $worker++) {
            $file = tempnam(sys_get_temp_dir(), 'sand-bench-load-');
            if (!is_string($file)) {
                throw new \RuntimeException('无法创建压测临时文件');
            }
            $files[$worker] = $file;
            if (!$canFork) {
                self::workerLoop($worker, $measureStart, $deadline, $warmupIterations, $iteration, $file);
                continue;
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('pcntl_fork 失败');
            }
            if ($pid === 0) {
                self::workerLoop($worker, $measureStart, $deadline, $warmupIterations, $iteration, $file);
                exit(0);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $samples = [];
        $iterations = 0;
        $workerErrors = [];
        $maxEnd = $measureStart;
        foreach ($files as $worker => $file) {
            $raw = is_file($file) ? file_get_contents($file) : false;
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($decoded)) {
                $workerErrors[] = 'worker ' . $worker . ' 结果不可读';
            } else {
                $iterations += (int) ($decoded['iterations'] ?? 0);
                $maxEnd = max($maxEnd, (float) ($decoded['ended_at'] ?? $measureStart));
                foreach (($decoded['samples'] ?? []) as $sample) {
                    if (is_array($sample)) {
                        $samples[] = $sample;
                    }
                }
            }
            @unlink($file);
        }

        $elapsed = max(0.001, $maxEnd - $measureStart);
        $summary = self::summarize($samples, $elapsed);
        $summary['label'] = $label;
        $summary['workers'] = $runningWorkers;
        $summary['requested_workers'] = $workers;
        $summary['duration_seconds'] = round($elapsed, 3);
        $summary['iterations'] = $iterations;
        $summary['worker_errors'] = $workerErrors;
        $summary['forked'] = $canFork;

        return $summary;
    }

    /** @param \Closure(int,int):list<array<string,mixed>> $iteration */
    private static function workerLoop(int $worker, float $measureStart, float $deadline, int $warmupIterations, \Closure $iteration, string $file): void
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
        $samples = [];
        $count = 0;
        while (microtime(true) < $deadline) {
            try {
                $batch = $iteration($worker, $count);
                foreach ($batch as $sample) {
                    if (is_array($sample)) {
                        $sample['worker'] = $worker;
                        $sample['iteration'] = $count;
                        $samples[] = $sample;
                    }
                }
            } catch (\Throwable $error) {
                $samples[] = [
                    'operation' => 'exception',
                    'ok' => false,
                    'status' => 0,
                    'latency_ms' => 0.0,
                    'error' => $error::class,
                    'worker' => $worker,
                    'iteration' => $count,
                ];
            }
            $count++;
        }
        file_put_contents($file, json_encode([
            'iterations' => $count,
            'samples' => $samples,
            'ended_at' => microtime(true),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param list<array<string,mixed>> $samples @return array<string,mixed> */
    private static function summarize(array $samples, float $elapsed): array
    {
        $latencies = [];
        $operations = [];
        $errors = 0;
        $statusCounts = [];
        $errorMessages = [];
        $failureExamples = [];
        foreach ($samples as $sample) {
            $operation = (string) ($sample['operation'] ?? 'unknown');
            $latency = (float) ($sample['latency_ms'] ?? 0.0);
            $ok = ($sample['ok'] ?? false) === true;
            $status = (int) ($sample['status'] ?? 0);
            $latencies[] = $latency;
            $operations[$operation] ??= ['latencies' => [], 'requests' => 0, 'errors' => 0];
            $operations[$operation]['latencies'][] = $latency;
            $operations[$operation]['requests']++;
            if (!$ok) {
                $errors++;
                $operations[$operation]['errors']++;
                $message = trim((string) ($sample['error'] ?? ''));
                if ($message !== '') {
                    $errorMessages[$message] = ($errorMessages[$message] ?? 0) + 1;
                }
                if (count($failureExamples) < 5) {
                    $failureExamples[] = [
                        'operation' => $operation,
                        'status' => $status,
                        'error' => $message,
                        'worker' => $sample['worker'] ?? null,
                        'iteration' => $sample['iteration'] ?? null,
                    ];
                }
            }
            $statusCounts[(string) $status] = ($statusCounts[(string) $status] ?? 0) + 1;
        }
        $requests = count($samples);
        $operationSummary = [];
        foreach ($operations as $operation => $row) {
            $operationSummary[$operation] = self::percentileSummary($row['latencies']) + [
                'requests' => $row['requests'],
                'errors' => $row['errors'],
                'error_rate' => $row['requests'] > 0 ? round($row['errors'] / $row['requests'], 6) : 1.0,
                'qps' => round($row['requests'] / $elapsed, 2),
            ];
        }

        return self::percentileSummary($latencies) + [
            'requests' => $requests,
            'errors' => $errors,
            'error_rate' => $requests > 0 ? round($errors / $requests, 6) : 1.0,
            'qps' => round($requests / $elapsed, 2),
            'status_counts' => $statusCounts,
            'error_messages' => $errorMessages,
            'failure_examples' => $failureExamples,
            'operations' => $operationSummary,
        ];
    }

    /** @param list<float> $latencies @return array{p50_ms:float,p95_ms:float,p99_ms:float,avg_ms:float,max_ms:float} */
    private static function percentileSummary(array $latencies): array
    {
        if ($latencies === []) {
            return ['p50_ms' => 0.0, 'p95_ms' => 0.0, 'p99_ms' => 0.0, 'avg_ms' => 0.0, 'max_ms' => 0.0];
        }
        sort($latencies);
        $pick = static function (float $quantile) use ($latencies): float {
            $index = (int) ceil($quantile * count($latencies)) - 1;

            return (float) $latencies[max(0, min(count($latencies) - 1, $index))];
        };

        return [
            'p50_ms' => round($pick(0.50), 3),
            'p95_ms' => round($pick(0.95), 3),
            'p99_ms' => round($pick(0.99), 3),
            'avg_ms' => round(array_sum($latencies) / count($latencies), 3),
            'max_ms' => round((float) max($latencies), 3),
        ];
    }
}
