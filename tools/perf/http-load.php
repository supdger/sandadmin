#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use SandadminPerf\HttpClient;
use SandadminPerf\IsolationGuard;
use SandadminPerf\LoadRunner;
use SandadminPerf\Redactor;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once __DIR__ . '/lib/HttpClient.php';
require_once __DIR__ . '/lib/LoadRunner.php';
require_once __DIR__ . '/lib/Redactor.php';
require_once __DIR__ . '/lib/IsolationGuard.php';

$options = getopt('', ['plan:', 'concurrency::', 'duration::', 'output::', 'server-root::', 'isolation-token::', 'help']);
if (isset($options['help'])) {
    echo <<<'TEXT'
用法：php tools/perf/http-load.php --plan=计划.json [--concurrency=4] [--duration=10] [--output=result.json]

计划 JSON：
{
  "base_url": "http://127.0.0.1:8791",
  "headers": {"Cookie": "sandadmin_session=..."},
  "requests": [
    {"name":"health_live","method":"GET","path":"/health/live","expected_status":200,"expect":"health"},
    {"name":"me_menus","method":"GET","path":"/api/admin/v1/me/menus","expected_status":200,"expect":"envelope"}
  ]
}

expect 可取 envelope（契约 code=OK）、health（status 字段为 ok/ready）、status（只看 HTTP 状态）。

正式压测前会用 --isolation-token（或 SAND_PERF_ISOLATION_TOKEN）与 --server-root 核验 8791 上的 Webman worker 属于已登记隔离实例。
TEXT;
    exit(0);
}
$planFile = (string) ($options['plan'] ?? '');
if ($planFile === '' || !is_file($planFile)) {
    fwrite(STDERR, "缺少可读的 --plan=计划.json\n");
    exit(2);
}
$concurrency = max(1, (int) ($options['concurrency'] ?? 4));
$duration = max(1, (int) ($options['duration'] ?? 10));
$plan = json_decode((string) file_get_contents($planFile), true);
if (!is_array($plan) || !is_string($plan['base_url'] ?? null) || !is_array($plan['requests'] ?? null) || $plan['requests'] === []) {
    fwrite(STDERR, "压测计划形状非法：需要 base_url 与非空 requests\n");
    exit(2);
}
$baseUrl = rtrim($plan['base_url'], '/');
try {
    IsolationGuard::endpoint($baseUrl);
} catch (Throwable $error) {
    fwrite(STDERR, Redactor::string($error->getMessage()) . "\n");
    exit(2);
}
$globalHeaders = is_array($plan['headers'] ?? null) ? $plan['headers'] : [];
$requests = [];
foreach ($plan['requests'] as $index => $request) {
    if (!is_array($request) || !is_string($request['path'] ?? null)) {
        fwrite(STDERR, '第 ' . ($index + 1) . " 个请求缺少 path\n");
        exit(2);
    }
    try {
        $url = IsolationGuard::requestUrl($baseUrl, $request['path']);
    } catch (Throwable $error) {
        fwrite(STDERR, '第 ' . ($index + 1) . ' 个请求越界：' . Redactor::string($error->getMessage()) . "\n");
        exit(2);
    }
    $requests[] = [
        'name' => is_string($request['name'] ?? null) ? $request['name'] : 'request_' . ($index + 1),
        'method' => strtoupper(is_string($request['method'] ?? null) ? $request['method'] : 'GET'),
        'url' => $url,
        'body' => array_key_exists('body', $request) ? json_encode($request['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        'headers' => is_array($request['headers'] ?? null) ? array_merge($globalHeaders, $request['headers']) : $globalHeaders,
        'expected_status' => (int) ($request['expected_status'] ?? 200),
        'expect' => (string) ($request['expect'] ?? 'status'),
    ];
    if ($requests[$index]['body'] !== null) {
        $requests[$index]['headers']['Content-Type'] = 'application/json';
    }
}
try {
    $serverRoot = is_string($options['server-root'] ?? null) && $options['server-root'] !== ''
        ? (string) $options['server-root']
        : dirname(__DIR__, 2) . '/server';
    $isolationToken = is_string($options['isolation-token'] ?? null) && $options['isolation-token'] !== ''
        ? (string) $options['isolation-token']
        : (is_string(getenv('SAND_PERF_ISOLATION_TOKEN')) ? (string) getenv('SAND_PERF_ISOLATION_TOKEN') : '');
    IsolationGuard::verifyRun($baseUrl, $serverRoot, $isolationToken);
} catch (Throwable $error) {
    fwrite(STDERR, Redactor::string($error->getMessage()) . "\n");
    exit(2);
}

$result = LoadRunner::run('http_load', $concurrency, $duration, static function (int $worker, int $iteration) use ($baseUrl, $requests): array {
    $requestIndex = ($worker + $iteration) % count($requests);
    $request = $requests[($requestIndex + count($requests)) % count($requests)];
    $response = HttpClient::request($request['method'], $request['url'], $request['headers'], $request['body'], 5.0);
    $redirectUnsafe = false;
    if ($response['status'] >= 300 && $response['status'] < 400 && ($response['headers']['location'] ?? '') !== '') {
        try {
            IsolationGuard::assertRedirectTarget((string) $response['headers']['location'], $baseUrl);
        } catch (Throwable $error) {
            $redirectUnsafe = true;
            $response['error'] = $error->getMessage();
        }
    }
    $ok = match ($request['expect']) {
        'envelope' => HttpClient::envelopeOk($response, $request['expected_status']),
        'health' => HttpClient::healthOk($response, $request['expected_status'], $request['expected_status'] === 200 ? 'ok' : 'not_ready'),
        default => $response['status'] === $request['expected_status'] && $response['error'] === '',
    };

    return [HttpClient::sample($request['name'], $response, $ok && !$redirectUnsafe)];
}, 1);

if (is_string($options['output'] ?? null) && $options['output'] !== '') {
    $output = (string) $options['output'];
    @mkdir(dirname($output), 0775, true);
    file_put_contents($output, json_encode(Redactor::data($result), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}
echo json_encode([
    'requests' => $result['requests'],
    'qps' => $result['qps'],
    'p50_ms' => $result['p50_ms'],
    'p95_ms' => $result['p95_ms'],
    'p99_ms' => $result['p99_ms'],
    'error_rate' => $result['error_rate'],
], JSON_UNESCAPED_SLASHES) . "\n";
exit(($result['worker_errors'] ?? []) === [] && (int) ($result['errors'] ?? 0) === 0 ? 0 : 1);
