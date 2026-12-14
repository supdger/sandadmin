#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 演练：数据库写入被锁定时 web worker 连接全部阻塞形成背压，解锁后恢复。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/chaos-lib.php';

$options = realdbOptions($argv, ['driver' => 'pgsql15', 'port' => '19431', 'workers' => '2', 'duration' => '3']);
$driver = (string) $options['driver'];
$port = (int) $options['port'];
$workers = (int) $options['workers'];
$duration = max(2, (int) $options['duration']);
$context = chaosStart('dbpool', $driver, $port, $workers);
$exitCode = 1;
$locked = false;
$samplerPid = 0;
$sentinel = (string) $context['out_dir'] . '/sampler.running';

try {
    $samplerPid = realdbStartSampler($port, (int) $context['db_port'], (int) $context['redis_port'], (string) $context['out_dir'] . '/sampler.csv', $sentinel);
    $pdo = $context['pdo'];
    if ($driver === 'mysql84') {
        $pdo->exec('LOCK TABLES sand_bench_write WRITE');
    } else {
        $pdo->beginTransaction();
        $pdo->exec('LOCK TABLE sand_bench_write IN ACCESS EXCLUSIVE MODE');
    }
    $locked = true;

    $scenarios = realdbScenarios(2000);
    $scenario = $scenarios['snowflake_batch_write'];
    $script = realdbWriteWrkScript((string) $context['out_dir'], 'dbpool-write-down', $scenario);
    $downFile = (string) $context['out_dir'] . '/dbpool-down-wrk.txt';
    $downCode = realdbCommand(
        ['wrk', '-t2', '-c16', '-d' . $duration . 's', '--latency', '-s', $script, (string) $context['base_url'] . '/api/dev/real-bench/id-batch'],
        (string) $context['root'] . '/server',
        [],
        $downFile,
    );

    if ($driver === 'mysql84') {
        $pdo->exec('UNLOCK TABLES');
    } elseif ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $locked = false;

    $script = realdbWriteWrkScript((string) $context['out_dir'], 'dbpool-write-recovery', $scenario);
    $recoveryFile = (string) $context['out_dir'] . '/dbpool-recovery-wrk.txt';
    $recoveryCode = realdbCommand(
        ['wrk', '-t2', '-c16', '-d' . $duration . 's', '--latency', '-s', $script, (string) $context['base_url'] . '/api/dev/real-bench/id-batch'],
        (string) $context['root'] . '/server',
        [],
        $recoveryFile,
    );
    realdbStopSampler($samplerPid, $sentinel);
    $samplerPid = 0;

    $down = realdbParseWrkJson($downFile);
    $recovery = realdbParseWrkJson($recoveryFile);
    $downErrors = chaosErrorCounts($down);
    $recoveryErrors = chaosErrorCounts($recovery);
    $downLost = $downErrors['connect'] + $downErrors['read'] + $downErrors['write'] + $downErrors['timeout'];
    $recoveryLost = $recoveryErrors['connect'] + $recoveryErrors['read'] + $recoveryErrors['write'] + $recoveryErrors['timeout'];
    $backpressureObserved = (int) $down['requests'] === 0 || $downLost > 0 || (int) $down['latency_p95_us'] >= 500000;
    $recovered = $recoveryCode === 0 && $recoveryLost === 0 && $recoveryErrors['status'] === 0 && (int) $recovery['requests'] > 0;
    $pass = $downCode === 0 && $backpressureObserved && $recovered;
    chaosWriteResult($context, 'db-pool-backpressure', [
        'pass' => $pass,
        'simulation' => '数据库写表排他锁使全部 web worker 的同步数据库连接阻塞；采样器记录连接占用',
        'backpressure_observed' => $backpressureObserved,
        'down' => ['requests' => (int) $down['requests'], 'errors' => $downErrors, 'lost_requests' => $downLost, 'p95_us' => (int) $down['latency_p95_us']],
        'recovery' => ['requests' => (int) $recovery['requests'], 'errors' => $recoveryErrors, 'lost_requests' => $recoveryLost, 'p95_us' => (int) $recovery['latency_p95_us']],
        'sampler' => 'sampler.csv',
    ]);
    $exitCode = $pass ? 0 : 1;
} catch (Throwable $error) {
    if ($locked) {
        try {
            if ($driver === 'mysql84') {
                $context['pdo']->exec('UNLOCK TABLES');
            } elseif ($context['pdo']->inTransaction()) {
                $context['pdo']->rollBack();
            }
        } catch (Throwable) {
        }
    }
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    file_put_contents((string) $context['out_dir'] . '/failure.txt', $error->getMessage() . "\n");
} finally {
    if ($samplerPid > 0) {
        realdbStopSampler($samplerPid, $sentinel);
    }
    chaosStop($context);
}
exit($exitCode);
