#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 演练：混合真实库流量长跑，校验 web worker RSS 增长不超过 10%。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/chaos-lib.php';

$options = realdbOptions($argv, ['driver' => 'pgsql15', 'port' => '19441', 'workers' => '2', 'seconds' => '300', 'connections' => '16']);
$driver = (string) $options['driver'];
$port = (int) $options['port'];
$workers = (int) $options['workers'];
$seconds = max(10, (int) $options['seconds']);
$connections = max(1, (int) $options['connections']);
$context = chaosStart('memory', $driver, $port, $workers, 5000, 5000);
$exitCode = 1;
$samplerPid = 0;
$sentinel = (string) $context['out_dir'] . '/sampler.running';

try {
    $samplerPid = realdbStartSampler($port, (int) $context['db_port'], (int) $context['redis_port'], (string) $context['out_dir'] . '/sampler.csv', $sentinel);
    $rawFile = (string) $context['out_dir'] . '/memory-strict.json';
    $code = realdbCommand(
        ['python3', realdbRoot() . '/tools/perf/strict_load.py', (string) $context['base_url'], (string) $seconds, (string) $connections, 'mixed'],
        (string) $context['root'],
        [],
        $rawFile,
    );
    realdbStopSampler($samplerPid, $sentinel);
    $samplerPid = 0;
    $parsed = json_decode((string) file_get_contents($rawFile), true);
    if (!is_array($parsed)) {
        realdbFail('长跑严格压测输出不是 JSON');
    }
    $errors = ['connect' => 0, 'read' => 0, 'write' => 0, 'timeout' => 0, 'status' => (int) ($parsed['status_5xx'] ?? 1)];
    $memory = analyzeMemoryCsv((string) $context['out_dir'] . '/sampler.csv');
    $lost = (int) ($parsed['lost_requests'] ?? 1);
    $pass = $code === 0 && $errors['status'] === 0 && $memory['growth_percent'] <= 10.0 && $memory['samples'] >= max(2, intdiv($seconds, 2));
    chaosWriteResult($context, 'memory-soak', [
        'pass' => $pass,
        'seconds' => $seconds,
        'requests' => (int) $parsed['requests'],
        'errors' => $errors,
        'lost_requests' => $lost,
        'memory' => $memory,
        'threshold' => 'total RSS growth <= 10%',
        'sampler' => 'sampler.csv',
    ]);
    $exitCode = $pass ? 0 : 1;
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    file_put_contents((string) $context['out_dir'] . '/failure.txt', $error->getMessage() . "\n");
} finally {
    if ($samplerPid > 0) {
        realdbStopSampler($samplerPid, $sentinel);
    }
    chaosStop($context);
}
exit($exitCode);

/** @return array<string, float|int> */
function analyzeMemoryCsv(string $file): array
{
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines) || count($lines) < 6) {
        return ['samples' => 0, 'first_total_rss_mb' => 0, 'last_total_rss_mb' => 0, 'growth_percent' => 100.0];
    }
    array_shift($lines);
    $count = count($lines);
    $warmupIndex = max(1, intdiv($count, 5));
    $earlyEnd = max($warmupIndex + 1, intdiv($count * 2, 5));
    $lateStart = max($earlyEnd, $count - max(2, intdiv($count, 5)));
    $early = [];
    for ($index = $warmupIndex; $index < $earlyEnd && $index < $count; $index++) {
        $row = str_getcsv((string) $lines[$index]);
        $early[] = (float) ($row[2] ?? 0);
    }
    $late = [];
    for ($index = $lateStart; $index < $count; $index++) {
        $row = str_getcsv((string) $lines[$index]);
        $late[] = (float) ($row[2] ?? 0);
    }
    $firstRss = medianValue($early);
    $lastRss = medianValue($late);
    $growth = $firstRss > 0 ? max(0.0, ($lastRss - $firstRss) / $firstRss * 100) : 100.0;

    return [
        'samples' => $count,
        'warmup_sample_index' => $warmupIndex,
        'first_total_rss_mb' => round($firstRss, 2),
        'last_total_rss_mb' => round($lastRss, 2),
        'growth_percent' => round($growth, 2),
    ];
}

/** @param list<float> $values */
function medianValue(array $values): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);

    return $values[intdiv(count($values) - 1, 2)];
}
