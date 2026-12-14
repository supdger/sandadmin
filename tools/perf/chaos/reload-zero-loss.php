#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 演练：Workerman 平滑 reload 期间零 5xx、零连接层丢请求。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/chaos-lib.php';

$options = realdbOptions($argv, ['driver' => 'pgsql15', 'port' => '19411', 'workers' => '12', 'duration' => '8', 'connections' => '16']);
$driver = (string) $options['driver'];
$port = (int) $options['port'];
$workers = (int) $options['workers'];
$duration = max(4, (int) $options['duration']);
$connections = max(1, (int) $options['connections']);
$context = chaosStart('reload', $driver, $port, $workers);
$exitCode = 1;

try {
    $rawFile = (string) $context['out_dir'] . '/reload-strict.json';
    $command = 'python3 ' . escapeshellarg(realdbRoot() . '/tools/perf/strict_load.py')
        . ' ' . escapeshellarg((string) $context['base_url'] . '/api/dev/real-bench/items/1')
        . ' ' . $duration . ' ' . $connections;
    $loadPid = chaosCommandAsync($command, $rawFile);
    sleep((int) floor($duration / 2));
    $reloadCode = realdbCommand(['php', 'start.php', 'reload', '-g'], (string) $context['root'] . '/server', $context['env'], (string) $context['out_dir'] . '/reload.log');
    chaosWaitPid($loadPid, $duration + 15);
    $parsed = json_decode((string) file_get_contents($rawFile), true);
    if (!is_array($parsed)) {
        realdbFail('严格压测输出不是 JSON');
    }
    $lost = (int) ($parsed['lost_requests'] ?? 1);
    $status5xx = (int) ($parsed['status_5xx'] ?? 1);
    $pass = $reloadCode === 0 && $lost === 0 && $status5xx === 0 && (int) $parsed['requests'] > 0;
    chaosWriteResult($context, 'reload-zero-loss', [
        'pass' => $pass,
        'reload_exit_code' => $reloadCode,
        'requests' => (int) $parsed['requests'],
        'statuses' => $parsed['statuses'] ?? [],
        'status_5xx' => $status5xx,
        'client_errors' => (int) ($parsed['client_errors'] ?? 0),
        'lost_requests' => $lost,
        'latency_ms' => $parsed['latency_ms'] ?? [],
        'raw_file' => basename($rawFile),
    ]);
    $exitCode = $pass ? 0 : 1;
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    file_put_contents((string) $context['out_dir'] . '/failure.txt', $error->getMessage() . "\n");
} finally {
    chaosStop($context);
}
exit($exitCode);
