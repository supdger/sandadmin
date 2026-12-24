#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use SandadminPerf\AuthLogin;
use SandadminPerf\DbProbe;
use SandadminPerf\HttpClient;
use SandadminPerf\IsolationGuard;
use SandadminPerf\LoadRunner;
use SandadminPerf\PerfMath;
use SandadminPerf\Redactor;
use SandadminPerf\ReportGenerator;
use SandadminPerf\WhitelistCommand;
use SandadminPerf\WorkerProcess;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once __DIR__ . '/lib/HttpClient.php';
require_once __DIR__ . '/lib/DbProbe.php';
require_once __DIR__ . '/lib/AuthLogin.php';
require_once __DIR__ . '/lib/PerfMath.php';
require_once __DIR__ . '/lib/LoadRunner.php';
require_once __DIR__ . '/lib/ReportGenerator.php';
require_once __DIR__ . '/lib/WorkerProcess.php';
require_once __DIR__ . '/lib/Redactor.php';
require_once __DIR__ . '/lib/WhitelistCommand.php';
require_once __DIR__ . '/lib/IsolationGuard.php';

foreach ($argv as $argument) {
    if (preg_match('/\A--(?:password|db-url|session-cookie)(?:=|\z)/', (string) $argument) === 1) {
        fwrite(STDERR, "口令、数据库 URL 和会话 token 不允许放在命令行；请用 SAND_PERF_PASSWORD、SAND_PERF_DB_URL、SAND_PERF_SESSION_COOKIE 环境变量\n");
        exit(2);
    }
}

$options = getopt('', [
    'base-url::', 'output:', 'db-type::', 'db-version::', 'quick', 'full', 'duration::', 'concurrency::', 'rounds::', 'login-rate::',
    'username::', 'server-root::', 'threshold::', 'isolation-token::',
    'skip-login', 'dry-run', 'help',
]);

if (isset($options['help'])) {
    echo <<<'TEXT'
用法：php tools/perf/bench-orchestrator.php --output=目录 [选项]

核心参数：
  --base-url=URL          被测服务，默认 http://127.0.0.1:8791
  --db-type=pgsql|mysql84 数据库类型标注，默认 pgsql
  --db-version=15|17|8.4     数据库版本标注；pgsql 支持 15/17，mysql84 固定 8.4
  --quick                 快档（默认）：本地/CI 60 秒内完成
  --full                  全档：默认更长时长、更高并发、更多内存轮次
  --duration=秒           单场景时长；覆盖快档/全档默认
  --concurrency=数        并发 worker 数
  --rounds=数             内存泄漏检测轮次
  --login-rate=次/秒      登录事务全局限速，默认 0.12；匹配默认验证码/登录安全限速
  --server-root=目录      Webman server 目录，默认仓库 server/
  --isolation-token=令牌  隔离实例令牌；也可用 SAND_PERF_ISOLATION_TOKEN
  --threshold=场景.键=值  覆盖阈值，可重复；键用 min_/max_/equals_ 前缀

真实鉴权压测参数（二选一，密钥只走环境变量，避免进入进程参数）：
  1. --username=账号，并设置 SAND_PERF_PASSWORD、SAND_PERF_DB_URL
     从专用测试库读取验证码坐标，走完整验证码 + 登录链；
  2. 设置 SAND_PERF_SESSION_COOKIE=64位会话token，并传 --skip-login
     复用已有会话，跳过登录事务场景，只压鉴权读取/reload/内存；仍需 SAND_PERF_DB_URL 做隔离数据库归属核验。

  --dry-run               不访问服务，产出明确标注的形状自测结果。
TEXT;
    exit(0);
}

$baseUrl = rtrim((string) ($options['base-url'] ?? 'http://127.0.0.1:8791'), '/');
try {
    $endpoint = IsolationGuard::endpoint($baseUrl);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}
$dbType = (string) ($options['db-type'] ?? 'pgsql');
if (!in_array($dbType, ['pgsql', 'mysql84'], true)) {
    fwrite(STDERR, "--db-type 只支持 pgsql|mysql84\n");
    exit(2);
}
$dbVersion = normalizeDbVersion($dbType, stringOption($options, 'db-version'));
if (array_key_exists('quick', $options) && array_key_exists('full', $options)) {
    fwrite(STDERR, "--quick 与 --full 只能选择一个\n");
    exit(2);
}
$full = array_key_exists('full', $options);
$mode = $full ? 'full' : 'quick';
$duration = positiveInt($options, 'duration', $full ? 30 : 2, 1, 3600);
$concurrency = positiveInt($options, 'concurrency', $full ? 8 : 2, 1, 128);
$rounds = positiveInt($options, 'rounds', $full ? 10 : 3, 2, 200);
$loginRate = boundedFloat($options, 'login-rate', 0.12, 0.01, 10.0);
$output = (string) ($options['output'] ?? '');
if ($output === '') {
    fwrite(STDERR, "缺少 --output=目录\n");
    exit(2);
}
if (!is_dir($output) && !mkdir($output, 0775, true) && !is_dir($output)) {
    fwrite(STDERR, "无法创建输出目录：{$output}\n");
    exit(2);
}
$serverRoot = (string) ($options['server-root'] ?? dirname(__DIR__, 2) . '/server');
foreach (['password' => 'SAND_PERF_PASSWORD', 'db-url' => 'SAND_PERF_DB_URL', 'session-cookie' => 'SAND_PERF_SESSION_COOKIE'] as $secretKey => $envName) {
    $envValue = getenv($envName);
    if (is_string($envValue) && $envValue !== '') {
        $options[$secretKey] = $envValue;
    }
}
$thresholds = parseThresholds($options['threshold'] ?? []);
$port = $endpoint['port'];
$isolationToken = stringOption($options, 'isolation-token') ?? (is_string(getenv('SAND_PERF_ISOLATION_TOKEN')) ? (string) getenv('SAND_PERF_ISOLATION_TOKEN') : '');
$expected = ['health_light', 'auth_login', 'auth_reads', 'smooth_reload', 'memory_resident'];
if (array_key_exists('skip-login', $options)) {
    $expected = array_values(array_diff($expected, ['auth_login']));
}

if (array_key_exists('dry-run', $options)) {
    $raw = ReportGenerator::dryRunBenchmark();
    $raw['mode'] = 'dry-run';
    $raw['environment']['db_type'] = $dbType;
    if ($dbVersion !== null) {
        $raw['environment']['db_version'] = $dbVersion;
    }
    $raw['environment']['base_url'] = $baseUrl;
    $raw['environment']['port'] = $port;
    $raw['thresholds'] = $thresholds;
    $raw['expected_scenarios'] = ['health_light', 'auth_login', 'auth_reads', 'smooth_reload', 'memory_resident'];
    writeJson($output . '/benchmark-result.json', $raw);
    echo json_encode(['output' => $output, 'dry_run' => true], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

try {
    if (!extension_loaded('curl')) {
        throw new RuntimeException('缺少 PHP curl 扩展');
    }
    if (!is_file($serverRoot . '/start.php')) {
        throw new RuntimeException('server-root 缺少 start.php：' . $serverRoot);
    }
    $dbUrl = stringOption($options, 'db-url');
    if ($dbUrl === null) {
        throw new InvalidArgumentException('实测必须提供 SAND_PERF_DB_URL，用于核验数据库会话属于同一 8791 隔离测试实例');
    }
    $isolation = IsolationGuard::verifyRun($baseUrl, $serverRoot, $isolationToken, $dbUrl);
    $environment = environmentFingerprint($baseUrl, $port, $dbType, $dbVersion);
    $environment['worker_count'] = $isolation['worker_count'];
    $environment['isolation_instance'] = $isolation['token'];

    $username = stringOption($options, 'username');
    $password = stringOption($options, 'password');
    $sessionCookie = stringOption($options, 'session-cookie');
    $skipLogin = array_key_exists('skip-login', $options);
    $probe = null;
    $cookie = null;
    if ($sessionCookie !== null) {
        if (preg_match('/\A[0-9a-f]{64}\z/i', $sessionCookie) !== 1) {
            throw new InvalidArgumentException('SAND_PERF_SESSION_COOKIE 必须是 64 位十六进制会话 token');
        }
        $cookie = strtolower($sessionCookie);
    }
    if (!$skipLogin || $cookie === null) {
        if ($username === null || $password === null || $dbUrl === null) {
            throw new InvalidArgumentException('真实登录压测需要 --username 以及 SAND_PERF_PASSWORD、SAND_PERF_DB_URL；或显式 SAND_PERF_SESSION_COOKIE + --skip-login');
        }
        $probe = new DbProbe($dbUrl);
        $login = AuthLogin::login($baseUrl, $probe, $username, $password, AuthLogin::writeHeaders($baseUrl));
        $cookie = $login['cookie'];
    }
    if ($cookie === null) {
        throw new RuntimeException('没有可用会话 Cookie');
    }

    $live = HttpClient::request('GET', $baseUrl . '/health/live', [], null, 5.0);
    if (!HttpClient::healthOk($live, 200, 'ok')) {
        throw new RuntimeException('基线 /health/live 不健康，拒绝开始压测，HTTP ' . $live['status'] . ' ' . $live['error']);
    }
    $ready = HttpClient::request('GET', $baseUrl . '/health/ready', [], null, 5.0);
    if (!HttpClient::healthOk($ready, 200, 'ready')) {
        throw new RuntimeException('基线 /health/ready 不健康，拒绝开始压测，HTTP ' . $ready['status'] . ' ' . $ready['error']);
    }
    $me = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', ['Cookie' => 'sandadmin_session=' . $cookie], null, 5.0);
    if (!HttpClient::envelopeOk($me)) {
        throw new RuntimeException('基线 /auth/me 不健康，拒绝开始压测');
    }

    $scenarios = [];

    $healthEndpoints = [
        ['health_live', '/health/live', 'ok'],
        ['health_ready', '/health/ready', 'ready'],
    ];
    $scenarios['health_light'] = LoadRunner::run('health_light', $concurrency, $duration, static function (int $worker, int $iteration) use ($baseUrl, $healthEndpoints): array {
        $endpointIndex = ($worker + $iteration) % count($healthEndpoints);
        $endpoint = $healthEndpoints[($endpointIndex + count($healthEndpoints)) % count($healthEndpoints)];
        $response = HttpClient::request('GET', $baseUrl . $endpoint[1], [], null, 5.0);
        return [HttpClient::sample($endpoint[0], $response, HttpClient::healthOk($response, 200, $endpoint[2]))];
    });

    if (!$skipLogin && $username !== null && $password !== null && $dbUrl !== null) {
        $loginWorkers = max(1, min(2, $concurrency));
        $scenarios['auth_login'] = LoadRunner::run('auth_login', $loginWorkers, $duration, static function () use ($baseUrl, $dbUrl, $username, $password): array {
            static $probe = null;
            if (!$probe instanceof DbProbe) {
                $probe = new DbProbe($dbUrl);
            }
            $login = AuthLogin::login($baseUrl, $probe, $username, $password, AuthLogin::writeHeaders($baseUrl));
            $latency = 0.0;
            $ok = true;
            $status = 0;
            $error = '';
            foreach ($login['samples'] as $sample) {
                $latency += (float) $sample['latency_ms'];
                $ok = $ok && ($sample['ok'] ?? false) === true;
                $status = (int) $sample['status'];
                if ((string) ($sample['error'] ?? '') !== '') {
                    $error = (string) $sample['error'];
                }
            }
            return [[
                'operation' => 'auth_login_transaction',
                'ok' => $ok,
                'status' => $status,
                'latency_ms' => $latency,
                'error' => $error,
            ]];
        }, 0, $loginRate);
    }

    $readEndpoints = authReadEndpoints();
    $readClosure = static function (int $worker, int $iteration) use ($baseUrl, $readEndpoints, $cookie): array {
        $endpointIndex = ($worker + $iteration) % count($readEndpoints);
        $endpoint = $readEndpoints[($endpointIndex + count($readEndpoints)) % count($readEndpoints)];
        $response = HttpClient::request('GET', $baseUrl . $endpoint[1], ['Cookie' => 'sandadmin_session=' . $cookie], null, 5.0);
        return [HttpClient::sample($endpoint[0], $response, HttpClient::envelopeOk($response))];
    };
    $scenarios['auth_reads'] = LoadRunner::run('auth_reads', $concurrency, $duration, $readClosure);
    $scenarios['smooth_reload'] = measureSmoothReload($baseUrl, $serverRoot, $cookie, $duration, $concurrency, $isolation['master_pid'], $isolation['master_identity']);
    $scenarios['memory_resident'] = measureMemoryResident($baseUrl, $port, $cookie, $readClosure, $concurrency, max(1, intdiv($duration, 2)), $rounds);

    $raw = [
        'kind' => 'benchmark',
        'mode' => $mode,
        'generated_at' => gmdate('c'),
        'environment' => $environment,
        'settings' => [
            'duration_seconds' => $duration,
            'concurrency' => $concurrency,
            'memory_rounds' => $rounds,
            'login_rate_per_second' => $loginRate,
            'skip_login' => $skipLogin,
        ],
        'thresholds' => $thresholds,
        'expected_scenarios' => $expected,
        'scenarios' => $scenarios,
    ];
    writeJson($output . '/benchmark-result.json', $raw);
    echo json_encode(['output' => $output, 'scenarios' => array_keys($scenarios)], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $error) {
    $raw = [
        'kind' => 'benchmark',
        'mode' => $mode,
        'generated_at' => gmdate('c'),
        'environment' => ['base_url' => $baseUrl, 'port' => $port, 'db_type' => $dbType],
        'thresholds' => $thresholds,
        'expected_scenarios' => $expected,
        'scenarios' => [],
        'error' => $error::class . ': ' . Redactor::string($error->getMessage()),
    ];
    writeJson($output . '/benchmark-result.json', $raw);
    fwrite(STDERR, "压测执行失败：" . Redactor::string($error->getMessage()) . "\n");
    exit(1);
}

/** @param array<string,mixed> $options */
function positiveInt(array $options, string $key, int $default, int $min, int $max): int
{
    $value = (int) ($options[$key] ?? $default);
    if ($value < $min || $value > $max) {
        fwrite(STDERR, "--{$key} 必须在 {$min}-{$max} 之间\n");
        exit(2);
    }
    return $value;
}


/** @param array<string,mixed> $options */
function boundedFloat(array $options, string $key, float $default, float $min, float $max): float
{
    $raw = $options[$key] ?? $default;
    $value = is_numeric($raw) ? (float) $raw : 0.0;
    if ($value < $min || $value > $max) {
        fwrite(STDERR, "--{$key} 必须在 {$min}-{$max} 之间
");
        exit(2);
    }
    return $value;
}

/** @param array<string,mixed> $options */
function stringOption(array $options, string $key): ?string
{
    $value = $options[$key] ?? null;
    return is_string($value) && $value !== '' ? $value : null;
}

/** @param mixed $raw @return array<string,array<string,int|float>> */
function parseThresholds(mixed $raw): array
{
    $items = is_array($raw) ? $raw : ($raw === '' || $raw === null || $raw === false ? [] : [$raw]);
    $result = [];
    foreach ($items as $item) {
        if (!is_string($item) || preg_match('/\A([a-z0-9_]+)\.((?:min|max|equals)_[a-z0-9_]+)=([0-9]+(?:\.[0-9]+)?)\z/', $item, $match) !== 1) {
            fwrite(STDERR, "阈值参数格式非法（应为 场景.min_qps=100）：" . (is_string($item) ? $item : 'non-string') . "\n");
            exit(2);
        }
        $result[$match[1]][$match[2]] = str_contains($match[3], '.') ? (float) $match[3] : (int) $match[3];
    }
    return $result;
}

function normalizeDbVersion(string $dbType, ?string $version): ?string
{
    if ($version === null) {
        return null;
    }
    $valid = $dbType === 'pgsql' ? ['15', '17'] : ['8.4'];
    if (!in_array($version, $valid, true)) {
        fwrite(STDERR, $dbType === 'pgsql' ? "pgsql --db-version 只支持 15|17\n" : "mysql84 --db-version 只支持 8.4\n");
        exit(2);
    }
    return $version;
}

function urlPort(string $baseUrl): int
{
    $parts = parse_url($baseUrl);
    if (!is_array($parts) || !is_string($parts['host'] ?? null)) {
        fwrite(STDERR, "--base-url 不可解析\n");
        exit(2);
    }
    if (isset($parts['port'])) {
        return (int) $parts['port'];
    }
    return (($parts['scheme'] ?? '') === 'https') ? 443 : 80;
}

/** @return list<array{0:string,1:string}> */
function authReadEndpoints(): array
{
    return [
        ['auth_me', '/api/admin/v1/auth/me'],
        ['my_menus', '/api/admin/v1/me/menus'],
        ['permission_tree', '/api/admin/v1/permission-tree'],
        ['menu_tree', '/api/admin/v1/menus/tree'],
        ['users_page', '/api/admin/v1/users?page=1&page_size=10'],
    ];
}

/** @return array<string,mixed> */
function measureSmoothReload(string $baseUrl, string $serverRoot, string $cookie, int $duration, int $concurrency, int $masterPid, string $masterIdentity): array
{
    if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
        throw new RuntimeException('reload 验证需要 pcntl');
    }
    $port = urlPort($baseUrl);
    $host = WorkerProcess::hostFromUrl($baseUrl);
    $beforeWorkers = WorkerProcess::snapshot($port, $host);
    if ($beforeWorkers === []) {
        throw new RuntimeException('找不到本机 Webman worker；reload 验证必须在运行服务的机器上执行');
    }
    WorkerProcess::assertSingleWorkerFamily($beforeWorkers, 'reload 验证');
    if ((int) $beforeWorkers[0]['ppid'] !== $masterPid || !WorkerProcess::processMatchesFingerprint($masterPid, $masterIdentity)) {
        throw new RuntimeException('reload 目标 master 已不是开场核验的隔离实例，拒绝执行');
    }
    $loadFile = tempnam(sys_get_temp_dir(), 'sand-reload-load-');
    if (!is_string($loadFile)) {
        throw new RuntimeException('无法创建 reload 采样文件');
    }
    $endpoints = authReadEndpoints();
    if (WorkerProcess::processFingerprint(getmypid()) === null) {
        @unlink($loadFile);
        throw new RuntimeException('当前系统无法核验进程启动身份，拒绝 fork reload 压测子进程');
    }
    $signalState = blockBenchExitSignals();
    $pid = pcntl_fork();
    if ($pid === -1) {
        restoreBenchExitSignals($signalState);
        @unlink($loadFile);
        throw new RuntimeException('reload 压测子进程 fork 失败');
    }
    if ($pid === 0) {
        restoreBenchExitSignals($signalState);
        $load = LoadRunner::run('smooth_reload', $concurrency, max(3, $duration), static function (int $worker, int $iteration) use ($baseUrl, $endpoints, $cookie): array {
            $endpointIndex = ($worker + $iteration) % count($endpoints);
            $endpoint = $endpoints[($endpointIndex + count($endpoints)) % count($endpoints)];
            $response = HttpClient::request('GET', $baseUrl . $endpoint[1], ['Cookie' => 'sandadmin_session=' . $cookie], null, 4.0);
            return [HttpClient::sample('reload_' . $endpoint[0], $response, HttpClient::envelopeOk($response))];
        }, 0);
        file_put_contents($loadFile, json_encode($load, JSON_UNESCAPED_SLASHES));
        exit(0);
    }
    $childSettled = false;
    $childFingerprint = null;
    $ownerPid = getmypid();
    register_shutdown_function(static function () use (&$childSettled, &$pid, &$childFingerprint, &$loadFile, $ownerPid): void {
        if (!$childSettled && getmypid() === $ownerPid && is_int($pid) && $pid > 0) {
            $childSettled = terminateReloadChild($pid, $childFingerprint);
            if ($childSettled) {
                @unlink($loadFile);
            }
        }
    });
    $childFingerprint = WorkerProcess::processFingerprint($pid);
    if ($childFingerprint === null) {
        restoreBenchExitSignals($signalState);
        throw new RuntimeException('reload 压测子进程启动身份不可核验');
    }
    $previousSignalHandlers = installBenchSignals();
    restoreBenchExitSignals($signalState);
    try {
        usleep(700000);
        $reloadStarted = microtime(true);
        $reloadResult = WhitelistCommand::webmanReload($serverRoot, $masterPid, $masterIdentity);
        $reloadOutput = $reloadResult['output'];
        $reloadCode = $reloadResult['code'];
        $reloadMs = round((microtime(true) - $reloadStarted) * 1000, 3);
        while (true) {
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid || $waited === -1) {
                break;
            }
            usleep(1000);
        }
        if ($waited !== $pid) {
            throw new RuntimeException('reload 压测子进程回收失败');
        }
        $childSettled = true;
        $decoded = json_decode((string) file_get_contents($loadFile), true);
        if ($childSettled) {
            @unlink($loadFile);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('reload 连续流量结果不可读');
        }
    } finally {
        restoreBenchSignals($previousSignalHandlers);
        if (!$childSettled) {
            $childSettled = terminateReloadChild($pid, $childFingerprint);
        }
        if ($childSettled) {
            @unlink($loadFile);
        }
    }
    $replacement = waitForWorkerReplacement($port, $host, $beforeWorkers, 10);
    $readyAfter = HttpClient::request('GET', $baseUrl . '/health/ready', [], null, 5.0);
    $decoded['reload_exit_code'] = $reloadCode;
    $decoded['reload_ms'] = $reloadMs;
    $decoded['reload_output_tail'] = array_slice($reloadOutput, -12);
    $decoded['ready_after_status'] = $readyAfter['status'];
    $decoded['workers_replaced'] = $replacement['workers_replaced'];
    $decoded['worker_replacement_ms'] = $replacement['worker_replacement_ms'];
    $decoded['worker_pids_before'] = array_map(static fn (array $worker): int => (int) $worker['pid'], $beforeWorkers);
    $decoded['worker_pids_after'] = array_map(static fn (array $worker): int => (int) $worker['pid'], $replacement['workers']);
    $gateFailed = $reloadCode !== 0 || $readyAfter['status'] !== 200 || $replacement['workers_replaced'] !== 1;
    if ($gateFailed) {
        $decoded['errors'] = (int) ($decoded['errors'] ?? 0) + 1;
        $decoded['error_rate'] = round($decoded['errors'] / max(1, (int) ($decoded['requests'] ?? 1)), 6);
    }
    return $decoded;
}

/** fork 到 shutdown 回收登记之间屏蔽退出信号，恢复后统一补派。 @return array{mask:list<int>|null,async:bool|null} */
function blockBenchExitSignals(): array
{
    $signals = [defined('SIGTERM') ? SIGTERM : 15, defined('SIGINT') ? SIGINT : 2];
    if (function_exists('pcntl_sigprocmask') && defined('SIG_BLOCK')) {
        $previousMask = [];
        if (pcntl_sigprocmask(SIG_BLOCK, $signals, $previousMask)) {
            return ['mask' => array_values(array_map('intval', $previousMask)), 'async' => null];
        }
    }
    $async = null;
    if (function_exists('pcntl_async_signals')) {
        $async = pcntl_async_signals();
        pcntl_async_signals(false);
    }

    return ['mask' => null, 'async' => $async];
}

/** @param array{mask:list<int>|null,async:bool|null} $state */
function restoreBenchExitSignals(array $state): void
{
    if (is_array($state['mask'] ?? null) && function_exists('pcntl_sigprocmask') && defined('SIG_SETMASK')) {
        pcntl_sigprocmask(SIG_SETMASK, $state['mask']);
    } elseif (is_bool($state['async'] ?? null) && function_exists('pcntl_async_signals')) {
        pcntl_async_signals((bool) $state['async']);
    }
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
}

/** @return array<int,mixed> */
function installBenchSignals(): array
{
    if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
        return [];
    }
    pcntl_async_signals(true);
    $previous = [];
    foreach ([defined('SIGTERM') ? SIGTERM : 15, defined('SIGINT') ? SIGINT : 2] as $signal) {
        $previous[$signal] = pcntl_signal_get_handler($signal);
        pcntl_signal($signal, static function (int $signalNumber): void {
            exit(128 + $signalNumber);
        });
    }

    return $previous;
}

/** @param array<int,mixed> $previous */
function restoreBenchSignals(array $previous): void
{
    if (!function_exists('pcntl_signal')) {
        return;
    }
    foreach ($previous as $signal => $handler) {
        pcntl_signal((int) $signal, $handler);
    }
}

function terminateReloadChild(int $pid, ?string $fingerprint): bool
{
    if (!function_exists('posix_kill') || $fingerprint === null) {
        return false;
    }
    if (WorkerProcess::processMatchesFingerprint($pid, $fingerprint)) {
        @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
    }
    $deadline = microtime(true) + 2.0;
    while (microtime(true) < $deadline) {
        $waited = pcntl_waitpid($pid, $status, WNOHANG);
        if ($waited === $pid || $waited === -1) {
            return true;
        }
        usleep(20000);
    }
    if (WorkerProcess::processMatchesFingerprint($pid, $fingerprint)) {
        @posix_kill($pid, defined('SIGKILL') ? SIGKILL : 9);
    }
    $killDeadline = microtime(true) + 1.0;
    while (microtime(true) < $killDeadline) {
        $waited = pcntl_waitpid($pid, $status, WNOHANG);
        if ($waited === $pid || $waited === -1) {
            return true;
        }
        usleep(10000);
    }

    return false;
}

/**
 * @param list<array{pid:int}> $beforeWorkers
 * @return array{workers_replaced:int,worker_replacement_ms:int|null,workers:list<array{pid:int,ppid:int,rss_kb:int}>}
 */
function waitForWorkerReplacement(int $port, string $host, array $beforeWorkers, int $timeoutSeconds): array
{
    $beforePids = array_map(static fn (array $worker): int => (int) $worker['pid'], $beforeWorkers);
    $started = microtime(true);
    $deadline = $started + $timeoutSeconds;
    $workers = [];
    while (microtime(true) <= $deadline) {
        $workers = WorkerProcess::snapshot($port, $host);
        $pids = array_map(static fn (array $worker): int => (int) $worker['pid'], $workers);
        if (count($workers) >= count($beforeWorkers) && array_intersect($beforePids, $pids) === []) {
            return [
                'workers_replaced' => 1,
                'worker_replacement_ms' => (int) round((microtime(true) - $started) * 1000),
                'workers' => $workers,
            ];
        }
        usleep(100000);
    }

    return ['workers_replaced' => 0, 'worker_replacement_ms' => null, 'workers' => $workers];
}

/**
 * @param Closure(int,int):list<array<string,mixed>> $readClosure
 * @return array<string,mixed>
 */
function measureMemoryResident(string $baseUrl, int $port, string $cookie, Closure $readClosure, int $concurrency, int $roundDuration, int $rounds): array
{
    $initial = WorkerProcess::snapshot($port, WorkerProcess::hostFromUrl($baseUrl));
    if ($initial === []) {
        throw new RuntimeException('找不到本机 Webman worker；内存检测必须在运行服务的机器上执行');
    }
    WorkerProcess::assertSingleWorkerFamily($initial, '内存检测');
    $points = [['x' => 0, 'y' => WorkerProcess::totalRssKb($initial)]];
    $roundRows = [];
    $requests = 0;
    $errors = 0;
    $transportErrors = 0;
    $serverErrors = 0;
    $qpsSum = 0.0;
    $p50 = 0.0;
    $p95 = 0.0;
    $p99 = 0.0;
    for ($round = 1; $round <= $rounds; $round++) {
        $row = LoadRunner::run('memory_round_' . $round, $concurrency, max(1, $roundDuration), $readClosure, 0);
        $snapshot = WorkerProcess::snapshot($port, WorkerProcess::hostFromUrl($baseUrl));
        if ($snapshot === []) {
            throw new RuntimeException('第 ' . $round . ' 轮后找不到 Webman worker');
        }
        $total = WorkerProcess::totalRssKb($snapshot);
        $points[] = ['x' => $round, 'y' => $total];
        $row['round'] = $round;
        $row['total_rss_kib'] = $total;
        $roundRows[] = $row;
        $requests += (int) $row['requests'];
        $errors += (int) $row['errors'];
        $transportErrors += (int) $row['transport_errors'];
        $serverErrors += (int) $row['server_errors'];
        $qpsSum += (float) $row['qps'];
        $p50 = max($p50, (float) $row['p50_ms']);
        $p95 = max($p95, (float) $row['p95_ms']);
        $p99 = max($p99, (float) $row['p99_ms']);
    }
    $slope = PerfMath::linearSlope($points);

    return [
        'requests' => $requests,
        'errors' => $errors,
        'error_rate' => $requests > 0 ? round($errors / $requests, 6) : 1.0,
        'qps' => round($qpsSum / $rounds, 2),
        'p50_ms' => round($p50, 3),
        'p95_ms' => round($p95, 3),
        'p99_ms' => round($p99, 3),
        'transport_errors' => $transportErrors,
        'server_errors' => $serverErrors,
        'memory_slope_kib_per_round' => round($slope, 3),
        'memory_samples_count' => count($points),
        'first_total_rss_kib' => (int) $points[0]['y'],
        'last_total_rss_kib' => (int) $points[count($points) - 1]['y'],
        'memory_points' => $points,
        'rounds' => $roundRows,
    ];
}

/** @return array<string,mixed> */
function environmentFingerprint(string $baseUrl, int $port, string $dbType, ?string $dbVersion): array
{
    return [
        'base_url' => $baseUrl,
        'port' => $port,
        'db_type' => $dbType,
        'db_version' => $dbVersion ?? 'unknown',
        'php_cli' => PHP_VERSION,
        'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
        'machine' => php_uname('m'),
        'cpu_cores' => cpuCores(),
        'memory_mib' => memoryMib(),
        'opcache_cli' => (bool) ini_get('opcache.enable_cli'),
        'time_utc' => gmdate('c'),
    ];
}

function cpuCores(): int
{
    $cpuinfo = @file_get_contents('/proc/cpuinfo');
    if (is_string($cpuinfo)) {
        return max(1, substr_count($cpuinfo, 'processor'));
    }
    return max(1, (int) trim((string) shell_exec('getconf _NPROCESSORS_ONLN 2>/dev/null')));
}

function memoryMib(): int
{
    $meminfo = @file_get_contents('/proc/meminfo');
    if (is_string($meminfo) && preg_match('/MemTotal:\s+(\d+)\s+kB/', $meminfo, $match) === 1) {
        return intdiv((int) $match[1], 1024);
    }
    return 0;
}

/** @param array<string,mixed> $data */
function writeJson(string $file, array $data): void
{
    $data = Redactor::data($data);
    if (file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        throw new RuntimeException('无法写入：' . $file);
    }
}
