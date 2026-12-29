<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 流式请求样本聚合器：0.1ms 延迟直方图 + 操作维度计数，不保留逐请求样本。 */
final class SampleStats
{
    /** @var array<int,int> */
    private array $histogram = [];

    /** @var array<string,array{histogram:array<int,int>,latency_sum:float,requests:int,errors:int,transport_errors:int,server_errors:int}> */
    private array $operations = [];

    private int $requests = 0;

    private int $errors = 0;

    private int $transportErrors = 0;

    private int $serverErrors = 0;

    private float $latencySum = 0.0;

    /** @var array<string,int> */
    private array $statusCounts = [];

    /** @var array<string,int> */
    private array $errorMessages = [];

    /** @var list<array<string,mixed>> */
    private array $failureExamples = [];

    /** @param array<string,mixed> $sample */
    public function add(array $sample): void
    {
        $operation = (string) ($sample['operation'] ?? 'unknown');
        $latency = max(0.0, (float) ($sample['latency_ms'] ?? 0.0));
        $ok = ($sample['ok'] ?? false) === true;
        $status = (int) ($sample['status'] ?? 0);
        $bucket = (int) round($latency * 10);
        $this->histogram[$bucket] = ($this->histogram[$bucket] ?? 0) + 1;
        $this->latencySum += $latency;
        $this->requests++;
        if (!isset($this->operations[$operation])) {
            $this->operations[$operation] = ['histogram' => [], 'latency_sum' => 0.0, 'requests' => 0, 'errors' => 0, 'transport_errors' => 0, 'server_errors' => 0];
        }
        $this->operations[$operation]['histogram'][$bucket] = ($this->operations[$operation]['histogram'][$bucket] ?? 0) + 1;
        $this->operations[$operation]['latency_sum'] += $latency;
        $this->operations[$operation]['requests']++;
        $isTransportError = $status === 0 || trim((string) ($sample['error'] ?? '')) !== '';
        $isServerError = $status >= 500 && $status <= 599;
        if ($isTransportError) {
            $this->transportErrors++;
            $this->operations[$operation]['transport_errors']++;
        }
        if ($isServerError) {
            $this->serverErrors++;
            $this->operations[$operation]['server_errors']++;
        }
        if (!$ok) {
            $this->errors++;
            $this->operations[$operation]['errors']++;
            $message = trim((string) ($sample['error'] ?? ''));
            if ($message !== '') {
                $this->errorMessages[$message] = ($this->errorMessages[$message] ?? 0) + 1;
            }
            if (count($this->failureExamples) < 5) {
                $this->failureExamples[] = [
                    'operation' => $operation,
                    'status' => $status,
                    'error' => $message,
                    'worker' => $sample['worker'] ?? null,
                    'iteration' => $sample['iteration'] ?? null,
                ];
            }
        }
        $this->statusCounts[(string) $status] = ($this->statusCounts[(string) $status] ?? 0) + 1;
    }

    /** @return array<string,mixed> */
    public function summary(float $elapsed): array
    {
        $operationSummary = [];
        foreach ($this->operations as $operation => $row) {
            $operationSummary[$operation] = self::histogramSummary($row['histogram'], $row['latency_sum'], $row['requests']) + [
                'requests' => $row['requests'],
                'errors' => $row['errors'],
                'error_rate' => $row['requests'] > 0 ? round($row['errors'] / $row['requests'], 6) : 1.0,
                'qps' => round($row['requests'] / $elapsed, 2),
                'transport_errors' => $row['transport_errors'],
                'server_errors' => $row['server_errors'],
            ];
        }

        return self::histogramSummary($this->histogram, $this->latencySum, $this->requests) + [
            'requests' => $this->requests,
            'errors' => $this->errors,
            'error_rate' => $this->requests > 0 ? round($this->errors / $this->requests, 6) : 1.0,
            'qps' => round($this->requests / $elapsed, 2),
            'transport_errors' => $this->transportErrors,
            'server_errors' => $this->serverErrors,
            'status_counts' => $this->statusCounts,
            'error_messages' => $this->errorMessages,
            'failure_examples' => $this->failureExamples,
            'operations' => $operationSummary,
        ];
    }

    /**
     * @param array<int,int> $histogram
     * @return array{p50_ms:float,p95_ms:float,p99_ms:float,avg_ms:float,max_ms:float}
     */
    private static function histogramSummary(array $histogram, float $latencySum, int $requests): array
    {
        if ($requests === 0 || $histogram === []) {
            return ['p50_ms' => 0.0, 'p95_ms' => 0.0, 'p99_ms' => 0.0, 'avg_ms' => 0.0, 'max_ms' => 0.0];
        }
        ksort($histogram, SORT_NUMERIC);
        $pick = static function (float $quantile) use ($histogram, $requests): float {
            $target = max(1, (int) ceil($quantile * $requests));
            $seen = 0;
            foreach ($histogram as $bucket => $count) {
                $seen += $count;
                if ($seen >= $target) {
                    return ((float) $bucket) / 10.0;
                }
            }

            return 0.0;
        };
        $maxBucket = 0;
        foreach ($histogram as $bucket => $count) {
            $maxBucket = max($maxBucket, (int) $bucket);
        }

        return [
            'p50_ms' => round($pick(0.50), 3),
            'p95_ms' => round($pick(0.95), 3),
            'p99_ms' => round($pick(0.99), 3),
            'avg_ms' => round($latencySum / $requests, 3),
            'max_ms' => round($maxBucket / 10.0, 3),
        ];
    }
}
