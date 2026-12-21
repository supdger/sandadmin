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
    'mode:', 'base-url:', 'server-root:', 'out:', 'db-url:', 'admin-username:', 'admin-password:',
    'db-type:', 'db-host:', 'db-port:', 'db-name:', 'db-user:', 'db-password:', 'setup-token:',
    'duration::', 'concurrency::', 'help',
]);
if (isset($options['help'])) {
    echo "php scripts/bench/chaos-drills.php --mode=reload|install-race|reconnect ...\n";
    exit(0);
}
$mode = (string) ($options['mode'] ?? '');
$baseUrl = rtrim((string) ($options['base-url'] ?? ''), '/');
$outFile = (string) ($options['out'] ?? '');
if ($mode === '' || $baseUrl === '' || $outFile === '') {
    fwrite(STDERR, "缺少 --mode、--base-url 或 --out\n");
    exit(2);
}

try {
    $result = match ($mode) {
        'reload' => drillReload($options, $baseUrl),
        'install-race' => drillInstallRace($options, $baseUrl),
        'reconnect' => drillReconnect($options, $baseUrl),
        default => throw new InvalidArgumentException('未知 mode：' . $mode),
    };
} catch (Throwable $error) {
    $result = ['mode' => $mode, 'pass' => false, 'error' => $error->getMessage()];
}
$result['generated_at'] = gmdate('c');
@mkdir(dirname($outFile), 0775, true);
file_put_contents($outFile, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo json_encode(['mode' => $mode, 'pass' => $result['pass'] ?? false], JSON_UNESCAPED_SLASHES) . "\n";
exit(($result['pass'] ?? false) ? 0 : 1);

/** @param array<string,mixed> $options @return array<string,mixed> */
function drillReload(array $options, string $baseUrl): array
{
    $serverRoot = requiredOption($options, 'server-root');
    $duration = max(3, (int) ($options['duration'] ?? 5));
    $concurrency = max(2, (int) ($options['concurrency'] ?? 6));
    [$probe, $username, $password] = authOptions($options);
    $writeHeaders = writeHeaders($baseUrl);
    $login = BenchAuth::login($baseUrl, $probe, $username, $password, $writeHeaders);
    $cookie = $login['cookie'];
    $loadFile = tempnam(sys_get_temp_dir(), 'sand-reload-load-');
    if (!is_string($loadFile)) {
        throw new RuntimeException('无法创建 reload 采样文件');
    }
    if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
        throw new RuntimeException('reload 演练需要 pcntl');
    }
    $pid = pcntl_fork();
    if ($pid === 0) {
        $load = BenchLoadRunner::run('reload_continuous_reads', $concurrency, $duration, function () use ($baseUrl, $cookie): array {
            $response = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/users?page=1&page_size=5', [
                'Cookie' => 'sandadmin_session=' . $cookie,
            ], null, 4.0);

            return [BenchHttp::sample('continuous_user_list', $response, BenchHttp::envelopeOk($response))];
        }, 0);
        file_put_contents($loadFile, json_encode($load, JSON_UNESCAPED_SLASHES));
        exit(0);
    }
    usleep(700000);
    $reloadStarted = microtime(true);
    exec('cd ' . escapeshellarg($serverRoot) . ' && php start.php reload -g 2>&1', $reloadOutput, $reloadCode);
    $reloadMs = round((microtime(true) - $reloadStarted) * 1000, 3);
    pcntl_waitpid($pid, $status);
    $decoded = json_decode((string) file_get_contents($loadFile), true);
    @unlink($loadFile);
    $load = is_array($decoded) ? $decoded : ['requests' => 0, 'errors' => 1, 'worker_errors' => ['load_result_missing']];
    $readyAfter = BenchHttp::request('GET', $baseUrl . '/health/ready', [], null, 5.0);
    $errors = [];
    if ($reloadCode !== 0) {
        $errors[] = 'start.php reload 退出码 ' . $reloadCode;
    }
    if (($load['errors'] ?? 1) !== 0 || (($load['worker_errors'] ?? ['x']) !== [])) {
        $errors[] = 'reload 期间连续请求存在失败';
    }
    if ($readyAfter['status'] !== 200) {
        $errors[] = 'reload 后 ready 非 200';
    }

    return [
        'mode' => 'reload',
        'pass' => $errors === [],
        'errors' => $errors,
        'reload_exit_code' => $reloadCode,
        'reload_ms' => $reloadMs,
        'reload_output_tail' => array_slice($reloadOutput, -12),
        'continuous_load' => $load,
        'ready_after_status' => $readyAfter['status'],
    ];
}

/** @param array<string,mixed> $options @return array<string,mixed> */
function drillInstallRace(array $options, string $baseUrl): array
{
    if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
        throw new RuntimeException('安装抢锁演练需要 pcntl');
    }
    $concurrency = max(2, min(10, (int) ($options['concurrency'] ?? 6)));
    $token = requiredOption($options, 'setup-token');
    $serverRoot = requiredOption($options, 'server-root');
    $installingLock = rtrim($serverRoot, '/\\') . '/runtime/installing.lock';
    $payload = [
        'site_origin' => $baseUrl,
        'db_type' => requiredOption($options, 'db-type'),
        'db_host' => requiredOption($options, 'db-host'),
        'db_port' => (string) requiredOption($options, 'db-port'),
        'db_name' => requiredOption($options, 'db-name'),
        'db_user' => requiredOption($options, 'db-user'),
        'db_password' => requiredOption($options, 'db-password'),
        'admin_username' => requiredOption($options, 'admin-username'),
        'admin_phone' => '13900003333',
        'admin_nickname' => '安装演练管理员',
        'admin_password' => requiredOption($options, 'admin-password'),
    ];
    $startAt = microtime(true) + 0.25;
    $children = [];
    $files = [];
    for ($worker = 0; $worker < $concurrency; $worker++) {
        $file = tempnam(sys_get_temp_dir(), 'sand-install-race-');
        if (!is_string($file)) {
            throw new RuntimeException('无法创建安装采样文件');
        }
        $files[$worker] = $file;
        $pid = pcntl_fork();
        if ($pid === 0) {
            if ($worker === 0) {
                while (microtime(true) < $startAt) {
                    usleep(1000);
                }
            } else {
                // 先让首请求进入安装临界区，再并发打入其余请求；这样测的是安装锁本身，
                // 不把“多个连接恰好被同一忙碌 worker 先 accept”这种调度噪声当成锁失败。
                $waitDeadline = microtime(true) + 2.0;
                while (!is_file($installingLock) && microtime(true) < $waitDeadline) {
                    usleep(1000);
                }
            }
            $response = BenchHttp::jsonRequest('POST', $baseUrl . '/api/setup/install', $payload, [
                'X-Requested-With' => 'XMLHttpRequest',
                'Origin' => $baseUrl,
                'X-Setup-Token' => $token,
            ], 60.0);
            $decoded = json_decode($response['body'], true);
            file_put_contents($file, json_encode([
                'status' => $response['status'],
                'latency_ms' => $response['latency_ms'],
                'curl_error' => $response['error'],
                'code' => is_array($decoded) ? ($decoded['code'] ?? null) : null,
                'body_tail' => substr($response['body'], 0, 300),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            exit(0);
        }
        $children[$pid] = $worker;
    }
    foreach ($children as $pid => $worker) {
        pcntl_waitpid($pid, $status);
    }
    $responses = [];
    foreach ($files as $worker => $file) {
        $decoded = json_decode((string) file_get_contents($file), true);
        $responses[$worker] = is_array($decoded) ? $decoded : ['status' => 0, 'code' => null, 'curl_error' => 'result_missing'];
        @unlink($file);
    }
    $successes = 0;
    $safeBlocked = 0;
    $unexpected = [];
    foreach ($responses as $worker => $response) {
        if ($response['status'] === 200 && $response['code'] === 'OK') {
            $successes++;
            continue;
        }
        $blockedCode = is_string($response['code'] ?? null) ? $response['code'] : '';
        $isSetupBlocked = in_array($response['status'], [403, 409], true)
            && in_array($blockedCode, ['SETUP_IN_PROGRESS', 'SETUP_ALREADY_INSTALLED', 'SETUP_TOKEN_INVALID'], true);
        $isStateBlocked = $response['status'] === 503 && $blockedCode === 'DEPENDENCY_UNAVAILABLE';
        if ($isSetupBlocked || $isStateBlocked) {
            $safeBlocked++;
            continue;
        }
        $unexpected[] = ['worker' => $worker, 'response' => $response];
    }
    $probe = new BenchDbProbe((string) requiredOption($options, 'db-url'));
    $evidence = $probe->installationEvidence();
    $adminCount = $probe->userCount((string) $payload['admin_username']);
    $errors = [];
    if ($successes !== 1) {
        $errors[] = '成功安装数不是 1：' . $successes;
    }
    if ($safeBlocked !== $concurrency - 1) {
        $errors[] = '安全拦截数不是并发数减 1：' . $safeBlocked;
    }
    if ($unexpected !== []) {
        $errors[] = '存在非预期安装响应';
    }
    if ($adminCount !== 1) {
        $errors[] = '管理员落库数不是 1：' . $adminCount;
    }

    return [
        'mode' => 'install-race',
        'pass' => $errors === [],
        'errors' => $errors,
        'concurrency' => $concurrency,
        'successes' => $successes,
        'safe_blocked' => $safeBlocked,
        'responses' => $responses,
        'unexpected' => $unexpected,
        'database_evidence' => $evidence,
        'admin_count' => $adminCount,
    ];
}

/** @param array<string,mixed> $options @return array<string,mixed> */
function drillReconnect(array $options, string $baseUrl): array
{
    [$probe, $username, $password] = authOptions($options);
    $writeHeaders = writeHeaders($baseUrl);
    $login = BenchAuth::login($baseUrl, $probe, $username, $password, $writeHeaders);
    $headers = ['Cookie' => 'sandadmin_session=' . $login['cookie']];
    $before = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 5.0);
    $beforeOk = BenchHttp::envelopeOk($before);
    $killed = $probe->terminateClientConnections();
    $samples = [];
    for ($index = 0; $index < 3; $index++) {
        $response = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 8.0);
        $samples[] = BenchHttp::sample('reconnect_auth_me_' . ($index + 1), $response, BenchHttp::envelopeOk($response));
        usleep(150000);
    }
    $errors = [];
    if (!$beforeOk) {
        $errors[] = '断连前基线请求失败';
    }
    foreach ($samples as $sample) {
        if (!$sample['ok']) {
            $errors[] = $sample['operation'] . ' 失败：HTTP ' . $sample['status'] . ' ' . ($sample['error'] ?? '');
        }
    }

    return [
        'mode' => 'reconnect',
        'pass' => $errors === [],
        'errors' => $errors,
        'killed_connections' => $killed,
        'before' => BenchHttp::sample('before_auth_me', $before, $beforeOk),
        'after_samples' => $samples,
    ];
}

/** @param array<string,mixed> $options @return array{0:BenchDbProbe,1:string,2:string} */
function authOptions(array $options): array
{
    return [
        new BenchDbProbe((string) requiredOption($options, 'db-url')),
        (string) requiredOption($options, 'admin-username'),
        (string) requiredOption($options, 'admin-password'),
    ];
}

/** @return array<string,string> */
function writeHeaders(string $baseUrl): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => $baseUrl,
    ];
}

/** @param array<string,mixed> $options */
function requiredOption(array $options, string $key): string
{
    $value = $options[$key] ?? null;
    if (!is_string($value) || $value === '') {
        throw new InvalidArgumentException('缺少 --' . $key);
    }

    return $value;
}
