#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 演练：Redis 临时断连时读缓存降级到数据库，恢复后重新走 Redis。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/chaos-lib.php';

$options = realdbOptions($argv, ['driver' => 'pgsql15', 'port' => '19421', 'workers' => '2', 'duration' => '4']);
$driver = (string) $options['driver'];
$port = (int) $options['port'];
$workers = (int) $options['workers'];
$duration = max(2, (int) $options['duration']);
$context = chaosStart('redis', $driver, $port, $workers);
$exitCode = 1;

try {
    $cacheUrl = (string) $context['base_url'] . '/api/dev/real-bench/cache-read';
    $warm = chaosHttpGet($cacheUrl);
    $redisName = (string) $context['redis_name'];
    realdbShell('docker network disconnect -f bridge ' . escapeshellarg($redisName) . ' >/dev/null');
    $duringProbe = chaosHttpGet($cacheUrl);

    $scenario = [
        'method' => 'GET',
        'path' => '/api/dev/real-bench/cache-read',
        'expect_status' => 200,
        'lua' => '',
    ];
    $script = realdbWriteWrkScript((string) $context['out_dir'], 'redis-cache-read', $scenario);
    $rawFile = (string) $context['out_dir'] . '/redis-down-wrk.txt';
    $code = realdbCommand(['wrk', '-t2', '-c16', '-d' . $duration . 's', '--latency', '-s', $script, $cacheUrl], (string) $context['root'] . '/server', [], $rawFile);
    realdbShell('docker network connect bridge ' . escapeshellarg($redisName) . ' >/dev/null');
    realdbWaitTcp('127.0.0.1', (int) $context['redis_port'], 15);
    $afterFirst = chaosHttpGet($cacheUrl);
    $afterSecond = chaosHttpGet($cacheUrl);
    $parsed = realdbParseWrkJson($rawFile);
    $errors = chaosErrorCounts($parsed);
    $fallback = $duringProbe['status'] === 200 && str_contains($duringProbe['body'], '"cache_state":"fallback"');
    $reconnected = $afterSecond['status'] === 200 && str_contains($afterSecond['body'], '"cache_state":"hit"');
    $lost = $errors['connect'] + $errors['read'] + $errors['write'] + $errors['timeout'];
    $pass = $code === 0 && $fallback && $reconnected && $errors['status'] === 0 && $lost === 0;
    chaosWriteResult($context, 'redis-disconnect', [
        'pass' => $pass,
        'warm_status' => $warm['status'],
        'during_status' => $duringProbe['status'],
        'fallback_observed' => $fallback,
        'after_first_state' => str_contains($afterFirst['body'], '"cache_state":"hit"') ? 'hit' : (str_contains($afterFirst['body'], '"cache_state":"miss"') ? 'miss' : 'unknown'),
        'after_second_state' => str_contains($afterSecond['body'], '"cache_state":"hit"') ? 'hit' : 'not-hit',
        'reconnected' => $reconnected,
        'requests' => (int) $parsed['requests'],
        'errors' => $errors,
        'lost_requests' => $lost,
        'latency_p95_us' => (int) $parsed['latency_p95_us'],
        'raw_file' => basename($rawFile),
    ]);
    $exitCode = $pass ? 0 : 1;
} catch (Throwable $error) {
    realdbShell('docker network connect bridge ' . escapeshellarg((string) $context['redis_name']) . ' >/dev/null 2>&1');
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    file_put_contents((string) $context['out_dir'] . '/failure.txt', $error->getMessage() . "\n");
} finally {
    chaosStop($context);
}
exit($exitCode);
