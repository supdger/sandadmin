#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use SandadminBench\BenchAuth;
use SandadminBench\BenchDbProbe;
use SandadminBench\BenchHttp;
use SandadminBench\BenchLoadRunner;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require dirname(__DIR__, 2) . '/tests/Benchmark/BenchHttp.php';
require dirname(__DIR__, 2) . '/tests/Benchmark/BenchDbProbe.php';
require dirname(__DIR__, 2) . '/tests/Benchmark/BenchAuth.php';
require dirname(__DIR__, 2) . '/tests/Benchmark/BenchLoadRunner.php';

$options = getopt('', [
    'base-url:', 'db-url:', 'admin-username:', 'admin-password:', 'out:',
    'duration::', 'concurrency::', 'write-concurrency::', 'quick', 'help',
]);
if (isset($options['help'])) {
    echo "php scripts/bench/dual-db-benchmark.php --base-url=http://127.0.0.1:8791 --db-url=pgsql://user:pass@127.0.0.1:5432/sand --admin-username=admin --admin-password=... --out=目录 [--duration=秒] [--concurrency=数] [--quick]\n";
    exit(0);
}
foreach (['base-url', 'db-url', 'admin-username', 'admin-password', 'out'] as $required) {
    if (!isset($options[$required]) || !is_string($options[$required]) || $options[$required] === '') {
        fwrite(STDERR, '缺少 --' . $required . "\n");
        exit(2);
    }
}

$baseUrl = rtrim((string) $options['base-url'], '/');
$parts = parse_url($baseUrl);
$port = is_array($parts) && is_int($parts['port'] ?? null) ? (int) $parts['port'] : 8791;
$quick = array_key_exists('quick', $options);
$duration = max(1, (int) ($options['duration'] ?? ($quick ? 3 : 10)));
$concurrency = max(1, min(32, (int) ($options['concurrency'] ?? ($quick ? 6 : 12))));
$writeConcurrency = max(1, min(16, (int) ($options['write-concurrency'] ?? max(2, intdiv($concurrency, 2)))));
// 登录链有意保留真实限流：预检 + 5 个并发登录在公开桶 20 次/秒以内。
$loginConcurrency = min(5, $concurrency);
$outDir = (string) $options['out'];
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "无法创建输出目录\n");
    exit(2);
}
$probe = new BenchDbProbe((string) $options['db-url']);
$origin = $baseUrl;
$writeHeaders = [
    'X-Requested-With' => 'XMLHttpRequest',
    'Origin' => $origin,
];
$username = (string) $options['admin-username'];
$password = (string) $options['admin-password'];

$live = BenchHttp::request('GET', $baseUrl . '/health/live');
if ($live['status'] !== 200 || !str_contains($live['body'], '"status":"ok"')) {
    fwrite(STDERR, "服务未存活\n");
    exit(2);
}
$ready = BenchHttp::request('GET', $baseUrl . '/health/ready');
if ($ready['status'] !== 200) {
    fwrite(STDERR, '服务未就绪：HTTP ' . $ready['status'] . ' ' . substr($ready['body'], 0, 240) . "\n");
    exit(2);
}

try {
    $loginResult = BenchAuth::login($baseUrl, $probe, $username, $password, $writeHeaders);
    $cookie = $loginResult['cookie'];
    $loginSamples = $loginResult['samples'];
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
$authHeaders = ['Cookie' => 'sandadmin_session=' . $cookie];
$authWriteHeaders = $writeHeaders + $authHeaders;

$stopFile = tempnam(sys_get_temp_dir(), 'sand-bench-stop-');
$sampleFile = tempnam(sys_get_temp_dir(), 'sand-bench-rss-');
if (!is_string($stopFile) || !is_string($sampleFile)) {
    fwrite(STDERR, "无法创建内存采样临时文件\n");
    exit(2);
}
@unlink($stopFile);
file_put_contents($sampleFile, '');
$samplerPid = null;
if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
    $samplerPid = pcntl_fork();
    if ($samplerPid === 0) {
        while (!is_file($stopFile)) {
            $snapshot = benchWorkers($port);
            if ($snapshot !== []) {
                file_put_contents($sampleFile, json_encode(['time' => microtime(true), 'workers' => $snapshot], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
            }
            usleep(500000);
        }
        exit(0);
    }
}

$memoryBefore = benchWorkers($port);
$scenarios = [];
$errors = [];
$startedAt = microtime(true);

try {
    $scenarios['list_reads'] = BenchLoadRunner::run('list_reads', $concurrency, $duration, function () use ($baseUrl, $authHeaders): array {
        return [
            benchGetSample('list_users', $baseUrl . '/api/admin/v1/users?page=1&page_size=20', $authHeaders),
            benchGetSample('list_roles', $baseUrl . '/api/admin/v1/roles?page=1&page_size=20', $authHeaders),
            benchGetSample('list_activity_log', $baseUrl . '/api/admin/v1/dashboard/activities', $authHeaders),
        ];
    });

    $scenarios['crud_roles'] = BenchLoadRunner::run('crud_roles', $writeConcurrency, $duration, function (int $worker, int $iteration) use ($baseUrl, $authWriteHeaders): array {
        $round = $iteration < 0 ? 'w' . abs($iteration) : 'i' . $iteration;
        $name = substr('bench-w' . $worker . '-' . $round, 0, 20);
        $headers = $authWriteHeaders;
        $headers['Idempotency-Key'] = 'bench-role-' . $worker . '-' . $round;
        $create = BenchHttp::jsonRequest('POST', $baseUrl . '/api/admin/v1/roles', [
            'name' => $name,
            'remark' => 'benchmark closed loop',
            'status' => 1,
        ], $headers, 8.0);
        $created = json_decode($create['body'], true);
        $id = is_array($created) && is_array($created['data'] ?? null) && is_string($created['data']['id'] ?? null) ? $created['data']['id'] : '';
        $samples = [BenchHttp::sample('crud_create', $create, BenchHttp::envelopeOk($create) && $id !== '')];
        if ($id === '') {
            return $samples;
        }
        $show = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/roles/' . rawurlencode($id), ['Cookie' => $headers['Cookie']], null, 8.0);
        $samples[] = BenchHttp::sample('crud_read', $show, BenchHttp::envelopeOk($show));
        $update = BenchHttp::jsonRequest('PUT', $baseUrl . '/api/admin/v1/roles/' . rawurlencode($id), [
            'name' => $name,
            'remark' => 'benchmark updated',
            'status' => 1,
        ], $authWriteHeaders, 8.0);
        $samples[] = BenchHttp::sample('crud_update', $update, BenchHttp::envelopeOk($update));
        $delete = BenchHttp::jsonRequest('DELETE', $baseUrl . '/api/admin/v1/roles/' . rawurlencode($id), [], $authWriteHeaders, 8.0);
        $samples[] = BenchHttp::sample('crud_delete', $delete, BenchHttp::envelopeOk($delete));

        return $samples;
    });

    $loginCookies = [];
    $loginFailed = [];
    $scenarios['login_token'] = BenchLoadRunner::run('login_token', $loginConcurrency, $duration, function (int $worker) use ($baseUrl, $username, $password, $writeHeaders, $options, &$loginCookies, &$loginFailed): array {
        if (($loginFailed[$worker] ?? false) === true) {
            return [];
        }
        if (!isset($loginCookies[$worker])) {
            static $probes = [];
            if (!isset($probes[$worker])) {
                $probes[$worker] = new BenchDbProbe((string) $options['db-url']);
            }
            try {
                $workerLogin = BenchAuth::login($baseUrl, $probes[$worker], $username, $password, $writeHeaders);
                $workerCookie = $workerLogin['cookie'];
                $samples = $workerLogin['samples'];
                $loginCookies[$worker] = $workerCookie;
                $me = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/auth/me', ['Cookie' => 'sandadmin_session=' . $workerCookie]);
                $samples[] = BenchHttp::sample('token_me', $me, BenchHttp::envelopeOk($me));

                return $samples;
            } catch (Throwable $error) {
                $loginFailed[$worker] = true;
                return [[
                    'operation' => 'login_password',
                    'ok' => false,
                    'status' => 0,
                    'latency_ms' => 0.0,
                    'error' => $error->getMessage(),
                ]];
            }
        }
        $me = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/auth/me', ['Cookie' => 'sandadmin_session=' . $loginCookies[$worker]]);

        return [BenchHttp::sample('token_me', $me, BenchHttp::envelopeOk($me))];
    }, 0);
} catch (Throwable $error) {
    $errors[] = $error->getMessage();
}

if ($samplerPid !== null && $samplerPid > 0) {
    file_put_contents($stopFile, '1');
    pcntl_waitpid($samplerPid, $status);
}
$memoryAfter = benchWorkers($port);
$memorySeries = [];
foreach (file($sampleFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $decoded = json_decode($line, true);
    if (is_array($decoded)) {
        $memorySeries[] = $decoded;
    }
}
@unlink($stopFile);
@unlink($sampleFile);

// 编号证据使用独立连接读取，避免压测并发进程共享同一 socket。
$evidenceProbe = new BenchDbProbe((string) $options['db-url']);
$memoryTotals = [];
foreach ($memorySeries as $memoryPoint) {
    $total = 0;
    foreach (($memoryPoint['workers'] ?? []) as $worker) {
        if (is_array($worker) && is_int($worker['rss_kb'] ?? null)) {
            $total += $worker['rss_kb'];
        }
    }
    $memoryTotals[] = $total;
}
$memorySeriesSummary = [
    'points' => count($memorySeries),
    'peak_total_kb' => $memoryTotals === [] ? 0 : max($memoryTotals),
    'last_ten_delta_kb' => count($memoryTotals) >= 11 ? $memoryTotals[count($memoryTotals) - 1] - $memoryTotals[count($memoryTotals) - 11] : 0,
];

$idEvidence = [
    'role' => $evidenceProbe->idShape('sand_system_role'),
    'login_captcha_during_login' => $loginResult['captcha_shape'],
    'session' => $evidenceProbe->idShape('sand_system_session'),
];
$idChecks = [
    'role_ids_unique' => $idEvidence['role']['rows'] === $idEvidence['role']['distinct_ids'],
    'captcha_ids_unique' => $idEvidence['login_captcha_during_login']['rows'] === $idEvidence['login_captcha_during_login']['distinct_ids'],
    'captcha_uses_snowflake_shape' => ($idEvidence['login_captcha_during_login']['max_id'] ?? 0) > 4294967295,
    'role_uses_bounded_auto_increment_shape' => ($idEvidence['role']['max_id'] ?? 0) > 0 && ($idEvidence['role']['max_id'] ?? 0) < 4294967295,
];
foreach ($scenarios as $name => $scenario) {
    if (($scenario['errors'] ?? 0) > 0 || ($scenario['worker_errors'] ?? []) !== []) {
        $errors[] = $name . ' 存在失败请求';
    }
}
foreach ($idChecks as $check => $passed) {
    if (!$passed) {
        $errors[] = '编号策略校验失败：' . $check;
    }
}

$result = [
    'meta' => [
        'generated_at' => gmdate('c'),
        'base_url' => $baseUrl,
        'db_driver' => $probe->driver(),
        'duration_seconds_per_scenario' => $duration,
        'concurrency' => $concurrency,
        'write_concurrency' => $writeConcurrency,
        'login_concurrency' => $loginConcurrency,
        'php' => PHP_VERSION,
        'elapsed_seconds' => round(microtime(true) - $startedAt, 3),
    ],
    'preflight' => [
        'login_samples' => $loginSamples,
        'ready_status' => $ready['status'],
    ],
    'scenarios' => $scenarios,
    'memory' => [
        'before' => $memoryBefore,
        'after' => $memoryAfter,
        'delta' => benchMemoryDelta($memoryBefore, $memoryAfter),
        'series' => $memorySeries,
        'series_summary' => $memorySeriesSummary,
    ],
    'id_strategy' => [
        'evidence' => $idEvidence,
        'checks' => $idChecks,
    ],
    'errors' => $errors,
    'pass' => $errors === [],
];
file_put_contents($outDir . '/result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
file_put_contents($outDir . '/report.md', benchMarkdown($result));
echo $outDir . "\n";
echo ($errors === [] ? "PASS\n" : "FAIL\n");
exit($errors === [] ? 0 : 1);

/** @param array<string,string> $headers */
function benchGetSample(string $operation, string $url, array $headers): array
{
    $response = BenchHttp::request('GET', $url, $headers, null, 8.0);

    return BenchHttp::sample($operation, $response, BenchHttp::envelopeOk($response));
}

/** @return list<array{pid:int,rss_kb:int}> */
function benchWorkers(int $port): array
{
    $rows = explode("\n", (string) shell_exec('ps -axo pid=,rss=,args= 2>/dev/null'));
    $workers = [];
    foreach ($rows as $row) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s+WorkerMan: worker process\s+webman\s+http:\/\/(?:0\.0\.0\.0|127\.0\.0\.1):' . $port . '\b/', $row, $match) === 1) {
            $workers[] = ['pid' => (int) $match[1], 'rss_kb' => (int) $match[2]];
        }
    }

    return $workers;
}

/** @param list<array{pid:int,rss_kb:int}> $before @param list<array{pid:int,rss_kb:int}> $after @return array<string,mixed> */
function benchMemoryDelta(array $before, array $after): array
{
    $beforeByPid = [];
    foreach ($before as $worker) {
        $beforeByPid[$worker['pid']] = $worker['rss_kb'];
    }
    $workers = [];
    $totalBefore = 0;
    $totalAfter = 0;
    $maxDelta = 0;
    foreach ($after as $worker) {
        $old = $beforeByPid[$worker['pid']] ?? null;
        $delta = $old === null ? 0 : $worker['rss_kb'] - $old;
        $workers[] = ['pid' => $worker['pid'], 'before_kb' => $old, 'after_kb' => $worker['rss_kb'], 'delta_kb' => $delta];
        $totalAfter += $worker['rss_kb'];
        $maxDelta = max($maxDelta, $delta);
    }
    foreach ($before as $worker) {
        $totalBefore += $worker['rss_kb'];
    }

    return [
        'workers' => $workers,
        'total_before_kb' => $totalBefore,
        'total_after_kb' => $totalAfter,
        'total_delta_kb' => $totalAfter - $totalBefore,
        'max_worker_delta_kb' => $maxDelta,
    ];
}

/** @param array<string,mixed> $result */
function benchMarkdown(array $result): string
{
    $lines = [
        '# SandAdmin Webman 双库压测报告',
        '',
        '- 时间（UTC）：' . $result['meta']['generated_at'],
        '- 数据库：' . $result['meta']['db_driver'],
        '- 地址：' . $result['meta']['base_url'],
        '- 结果：' . ($result['pass'] ? 'PASS' : 'FAIL'),
        '',
        '| 场景 | 请求数 | QPS | P50 ms | P95 ms | P99 ms | 错误率 |',
        '| --- | ---: | ---: | ---: | ---: | ---: | ---: |',
    ];
    foreach ($result['scenarios'] as $name => $row) {
        $lines[] = '| ' . $name . ' | ' . $row['requests'] . ' | ' . $row['qps'] . ' | ' . $row['p50_ms'] . ' | ' . $row['p95_ms'] . ' | ' . $row['p99_ms'] . ' | ' . $row['error_rate'] . ' |';
    }
    $delta = $result['memory']['delta'];
    $lines[] = '';
    $lines[] = '## Worker 内存';
    $lines[] = '';
    $lines[] = '- 压测前 RSS 合计：' . round($delta['total_before_kb'] / 1024, 2) . ' MiB';
    $lines[] = '- 压测后 RSS 合计：' . round($delta['total_after_kb'] / 1024, 2) . ' MiB';
    $lines[] = '- 合计增量：' . round($delta['total_delta_kb'] / 1024, 2) . ' MiB；单 worker 最大增量：' . round($delta['max_worker_delta_kb'] / 1024, 2) . ' MiB';
    $series = $result['memory']['series_summary'] ?? ['points' => count($result['memory']['series']), 'peak_total_kb' => 0, 'last_ten_delta_kb' => 0];
    $lines[] = '- 连续采样点数：' . $series['points'] . '；RSS 峰值：' . round($series['peak_total_kb'] / 1024, 2) . ' MiB；末 10 点增量：' . round($series['last_ten_delta_kb'] / 1024, 2) . ' MiB';
    $lines[] = '';
    $lines[] = '## 编号策略证据';
    $lines[] = '';
    foreach ($result['id_strategy']['checks'] as $check => $passed) {
        $lines[] = '- ' . $check . '：' . ($passed ? 'PASS' : 'FAIL');
    }
    if (($result['errors'] ?? []) !== []) {
        $lines[] = '';
        $lines[] = '## 失败项';
        foreach ($result['errors'] as $error) {
            $lines[] = '- ' . $error;
        }
    }

    return implode("\n", $lines) . "\n";
}
