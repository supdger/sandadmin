#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/**
 * 真实库并发压测编排：PostgreSQL 15/17、MySQL 8.4、Redis、Workerman 多进程。
 * 用法：php tools/perf/real-db-run.php [--driver=pgsql15|pgsql17|mysql84|all] [--quick]
 *       [--duration=秒] [--repeat=次数] [--workers=数] [--connections=数] [--items=行数] [--events=行数]
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/realdb.php';

$options = realdbOptions($argv, [
    'driver' => 'pgsql15',
    'duration' => '30',
    'repeat' => '3',
    'workers' => '4',
    'threads' => '4',
    'connections' => '64',
    'items' => '15000',
    'events' => '3000000',
    'port' => '19201',
]);
if (isset($options['quick'])) {
    $options['duration'] = $options['duration'] === '30' ? '5' : $options['duration'];
    $options['repeat'] = $options['repeat'] === '3' ? '1' : $options['repeat'];
    $options['events'] = $options['events'] === '3000000' ? '500000' : $options['events'];
}
$driverOption = (string) $options['driver'];
$drivers = $driverOption === 'all' ? ['pgsql15', 'pgsql17', 'mysql84'] : [$driverOption];
foreach ($drivers as $driver) {
    if (!in_array($driver, ['pgsql15', 'pgsql17', 'mysql84'], true)) {
        realdbFail('未知 driver：' . $driver);
    }
}
$duration = max(1, (int) $options['duration']);
$repeat = max(1, (int) $options['repeat']);
$workers = max(1, (int) $options['workers']);
$threads = max(1, (int) $options['threads']);
$connections = max(1, (int) $options['connections']);
$items = max(100, (int) $options['items']);
$events = max(1000, (int) $options['events']);
$port = max(1024, (int) $options['port']);
$channelPort = $port + 1;
$root = realdbRoot();
$serverRoot = $root . '/server';

realdbRequireTool('docker');
realdbRequireTool('wrk');
realdbRequireTool('lsof');
if (!is_file($serverRoot . '/vendor/autoload.php')) {
    realdbFail('server/vendor 未安装');
}

$runId = gmdate('Ymd\THis\Z') . '-' . getmypid();
$redisName = 'sandbench-redis-' . $runId;
$resultsRoot = $serverRoot . '/runtime/real-db-bench/' . $runId;
if (!mkdir($resultsRoot, 0775, true) && !is_dir($resultsRoot)) {
    realdbFail('无法创建输出目录 ' . $resultsRoot);
}

$redisPort = 0;
$jwtCreated = null;
$unlinkFixture = null;
$exitCode = 0;
$driverSummaries = [];

try {
    realdbStartContainer($redisName, 'redis:7', [], '6379');
    $redisPort = realdbContainerPort($redisName, '6379');
    realdbWaitTcp('127.0.0.1', $redisPort, 20);
    $jwtCreated = realdbEnsureJwt($serverRoot);
    $unlinkFixture = realdbLinkFixture($root);

    foreach ($drivers as $driverIndex => $driver) {
        $dbName = 'sandbench-db-' . $driver . '-' . $runId;
        $image = match ($driver) {
            'pgsql15' => 'postgres:15',
            'pgsql17' => 'postgres:17',
            'mysql84' => 'mysql:8.4',
        };
        $insidePort = $driver === 'mysql84' ? '3306' : '5432';
        $containerEnv = $driver === 'mysql84'
            ? ['MYSQL_ROOT_PASSWORD' => 'root', 'MYSQL_DATABASE' => 'sandbench', 'MYSQL_USER' => 'sand', 'MYSQL_PASSWORD' => 'sand']
            : ['POSTGRES_USER' => 'sand', 'POSTGRES_PASSWORD' => 'sand', 'POSTGRES_DB' => 'sandbench'];
        realdbStartContainer($dbName, $image, $containerEnv, $insidePort);
        $dbPort = realdbContainerPort($dbName, $insidePort);
        realdbWaitTcp('127.0.0.1', $dbPort, 30);
        waitDatabaseReady($driver, $dbName, $dbPort);

        $dsnScheme = $driver === 'mysql84' ? 'mysql' : 'pgsql';
        $dsn = $dsnScheme . '://sand:sand@127.0.0.1:' . $dbPort . '/sandbench';
        $migrateLog = $resultsRoot . '/' . $driver . '-migrate.log';
        $migrateCode = realdbCommand(
            ['php', 'server/bin/migrate.php', 'up', '--dsn=' . $dsn, '--recovery-point=realdb-' . $runId],
            $root,
            ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')],
            $migrateLog,
        );
        if ($migrateCode !== 0) {
            realdbFail($driver . ' 宿主迁移失败，详情见 ' . $migrateLog);
        }
        $pdo = realdbPdo($driver, $dbPort);
        realdbApplySchema($pdo, $driver);
        realdbSeed($pdo, $driver, $items, $events, $workers);

        $driverPort = $port + ($driverIndex * 10);
        $driverChannelPort = $channelPort + ($driverIndex * 10);
        $env = realdbServerEnv($driver, $dbPort, $redisPort, $driverPort, $driverChannelPort, $workers);
        $outDir = $resultsRoot . '/' . $driver;
        if (!mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            realdbFail('无法创建输出目录 ' . $outDir);
        }
        file_put_contents($outDir . '/env.json', json_encode(environmentFingerprint($driver, $driverPort, $workers, $dbPort, $redisPort, $items, $events, $duration, $repeat), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        $started = false;
        $samplerPid = 0;
        $sentinel = $outDir . '/sampler.running';
        try {
            realdbStartServer($root, $env, $outDir . '/start.log');
            $started = true;
            $baseUrl = 'http://127.0.0.1:' . $driverPort;
            realdbWaitHttp($baseUrl . '/health/live', 20);
            foreach (realdbScenarios($items) as $name => $scenario) {
                $check = checkScenario($baseUrl, $name, $scenario);
                if ($check !== null) {
                    realdbFail($driver . '/' . $name . ' 预检失败：' . $check);
                }
            }
            $memoryBefore = realdbWorkerSnapshot($driverPort);
            $samplerPid = realdbStartSampler($driverPort, $dbPort, $redisPort, $outDir . '/sampler.csv', $sentinel);
            $scenarioResults = [];
            foreach (realdbScenarios($items) as $name => $scenario) {
                $runs = [];
                for ($round = 1; $round <= $repeat; $round++) {
                    if ($name === 'outbox_consume') {
                        realdbResetOutbox($pdo);
                    }
                    $run = realdbRunWrk($outDir, $name . '-' . $round, $scenario, $baseUrl, $root, $env, $threads, $connections, $duration);
                    if ($name === 'outbox_consume') {
                        $run['consumed_events'] = (int) $pdo->query("SELECT COUNT(*) FROM sand_bench_event_outbox WHERE state = 'consumed'")->fetchColumn();
                        $run['outbox_saturated'] = $run['consumed_events'] >= (int) floor($events * 0.8);
                    }
                    $runs[] = $run;
                }
                $scenarioResults[$name] = realdbSummarize($runs);
                $strictFile = $outDir . '/' . $name . '-strict.json';
                $strictArgs = [
                    'python3',
                    $root . '/tools/perf/strict_load.py',
                    $baseUrl . $scenario['path'],
                    '10',
                    '16',
                    'fixed',
                    (string) $scenario['method'],
                    (string) ($scenario['body'] ?? ''),
                ];
                $cookie = '';
                foreach (($scenario['headers'] ?? []) as $header => $value) {
                    if (strtolower((string) $header) === 'cookie') {
                        $cookie = (string) $value;
                    }
                }
                $strictArgs[] = $cookie;
                $strictCode = realdbCommand($strictArgs, $root, [], $strictFile);
                $strict = json_decode((string) file_get_contents($strictFile), true);
                if ($strictCode !== 0 || !is_array($strict)) {
                    throw new RuntimeException($name . ' 严格错误率校验执行失败');
                }
                $strict['file'] = basename($strictFile);
                $strict['error_rate'] = ((int) ($strict['client_errors'] ?? 0) + (int) ($strict['status_5xx'] ?? 0)) / max(1, (int) ($strict['requests'] ?? 0));
                $scenarioResults[$name]['strict_validation'] = $strict;
            }
            realdbStopSampler($samplerPid, $sentinel);
            $samplerPid = 0;
            $samplerSummary = realdbSummarizeSampler($outDir . '/sampler.csv');
            $memoryAfter = realdbWorkerSnapshot($driverPort);
            realdbStopServer($root, $env, $outDir . '/stop.log');
            $started = false;
            realdbWaitPortFree($driverPort, 10);

            $gate = realdbEvaluate($scenarioResults);
            $result = [
                'driver' => $driver,
                'scenarios' => $scenarioResults,
                'gate' => $gate,
                'memory_before' => $memoryBefore,
                'memory_after' => $memoryAfter,
                'sampler' => 'sampler.csv',
                'sampler_summary' => $samplerSummary,
            ];
            file_put_contents($outDir . '/result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            file_put_contents($outDir . '/report.md', realdbRenderReport($scenarioResults, $gate, $driver, ['workers' => $workers], $memoryBefore, $memoryAfter, $samplerSummary));
            $driverSummaries[$driver] = [
                'out_dir' => $outDir,
                'gate_pass' => $gate['pass'],
                'scenarios' => array_map(static fn(array $row): array => [
                    'qps_median' => $row['qps_median'],
                    'p95_us_median' => $row['p95_us_median'],
                    'p99_us_median' => $row['p99_us_median'],
                ], $scenarioResults),
            ];
            if (!$gate['pass']) {
                $exitCode = 1;
            }
        } finally {
            if ($samplerPid > 0) {
                realdbStopSampler($samplerPid, $sentinel);
            }
            if ($started) {
                realdbStopServer($root, $env, $outDir . '/stop-error.log');
            }
            realdbRemoveContainer($dbName);
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    file_put_contents($resultsRoot . '/failure.txt', $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if ($redisPort > 0) {
        realdbRemoveContainer($redisName);
    }
    if ($unlinkFixture instanceof Closure) {
        $unlinkFixture();
    }
    if (is_string($jwtCreated) && is_file($jwtCreated)) {
        unlink($jwtCreated);
    }
}

file_put_contents($resultsRoot . '/summary.json', json_encode([
    'run_id' => $runId,
    'drivers' => $driverSummaries,
    'finished_time_utc' => gmdate('c'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo $resultsRoot . "\n";
echo $exitCode === 0 ? "PASS\n" : "FAIL\n";
exit($exitCode);

function waitDatabaseReady(string $driver, string $container, int $port): void
{
    $deadline = time() + 60;
    while (time() < $deadline) {
        try {
            $pdo = realdbPdo($driver, $port);
            $pdo->query('SELECT 1');
            return;
        } catch (Throwable) {
            usleep(500000);
        }
    }
    realdbFail($driver . ' 数据库未就绪');
}

/** @param array<string, mixed> $scenario */
function checkScenario(string $baseUrl, string $name, array $scenario): ?string
{
    $headers = [];
    foreach (($scenario['headers'] ?? []) as $header => $value) {
        $headers[] = $header . ': ' . $value;
    }
    $context = stream_context_create([
        'http' => [
            'method' => (string) $scenario['method'],
            'header' => implode("\r\n", $headers),
            'content' => (string) ($scenario['body'] ?? ''),
            'timeout' => 5,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($baseUrl . $scenario['path'], false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }
    if ($status !== (int) $scenario['expect_status']) {
        return 'HTTP ' . $status . '，预期 ' . $scenario['expect_status'] . '，响应 ' . substr((string) $body, 0, 200);
    }
    if (!is_string($body) || !str_contains($body, '"code":"OK"')) {
        return '响应缺少成功契约';
    }

    return null;
}

/** @return array<string, mixed> */
function environmentFingerprint(string $driver, int $port, int $workers, int $dbPort, int $redisPort, int $items, int $events, int $duration, int $repeat): array
{
    $cpuModel = '';
    $cpuinfo = @file_get_contents('/proc/cpuinfo');
    if (is_string($cpuinfo) && preg_match('/model name\s*:\s*(.+)/', $cpuinfo, $match) === 1) {
        $cpuModel = trim($match[1]);
    }
    $memKb = 0;
    $meminfo = @file_get_contents('/proc/meminfo');
    if (is_string($meminfo) && preg_match('/MemTotal:\s+(\d+)\s+kB/', $meminfo, $match) === 1) {
        $memKb = (int) $match[1];
    }

    return [
        'time_utc' => gmdate('c'),
        'php' => PHP_VERSION,
        'driver' => $driver,
        'port' => $port,
        'workers' => $workers,
        'db_port' => $dbPort,
        'redis_port' => $redisPort,
        'items' => $items,
        'events' => $events,
        'duration_seconds' => $duration,
        'repeat' => $repeat,
        'cpu_model' => $cpuModel,
        'cpu_cores' => (int) trim((string) shell_exec('nproc 2>/dev/null')),
        'memory_mb' => round($memKb / 1024, 0),
        'docker' => trim((string) shell_exec('docker version --format "{{.Server.Version}}" 2>/dev/null')),
    ];
}
