#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use SandadminPerf\AuthLogin;
use SandadminPerf\DbProbe;
use SandadminPerf\HttpClient;
use SandadminPerf\IsolationGuard;
use SandadminPerf\RecoveryRegistry;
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
require_once __DIR__ . '/lib/WorkerProcess.php';
require_once __DIR__ . '/lib/ReportGenerator.php';
require_once __DIR__ . '/lib/Redactor.php';
require_once __DIR__ . '/lib/WhitelistCommand.php';
require_once __DIR__ . '/lib/RecoveryRegistry.php';
require_once __DIR__ . '/lib/IsolationGuard.php';

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $signalHandler = static function (int $signal): void {
        exit(128 + $signal);
    };
    pcntl_signal(SIGINT, $signalHandler);
    pcntl_signal(SIGTERM, $signalHandler);
}

foreach ($argv as $argument) {
    if (preg_match('/\A--(?:password|db-url|session-cookie)(?:=|\z)/', (string) $argument) === 1) {
        fwrite(STDERR, "口令、数据库 URL 和会话 token 不允许放在命令行；请用 SAND_PERF_PASSWORD、SAND_PERF_DB_URL、SAND_PERF_SESSION_COOKIE 环境变量\n");
        exit(2);
    }
}

$options = getopt('', [
    'base-url::', 'output:', 'db-type::', 'db-version::', 'db-container::', 'redis-container::',
    'redis-down-cmd::', 'redis-up-cmd::', 'username::', 'isolation-token::',
    'server-root::', 'recovery-timeout::', 'hold-ms::', 'only::', 'quick', 'full', 'dry-run', 'help',
]);

if (isset($options['help'])) {
    echo <<<'TEXT'
用法：php tools/perf/chaos-orchestrator.php --output=目录 [选项]

演练：
  database_restart   数据库连接瞬断/容器重启后自动重连，禁止死连接池永久 500
  redis_degradation  Redis 瞬断期间受控降级，恢复后就绪探针回到 ready
  worker_restart     kill -9 单个 Webman worker 后自动拉起，会话状态保持一致

参数：
  --base-url=URL              默认 http://127.0.0.1:8791
  --db-type=pgsql|mysql84     数据库类型标注，默认 pgsql
  --db-version=15|17|8.4      数据库版本标注；pgsql 支持 15/17，mysql84 固定 8.4
  SAND_PERF_DB_URL=URL          数据库管理连接；无 --db-container 时用于切断客户端连接
  --db-container=名称         用 docker restart 注入数据库重启
  --redis-container=名称      用 docker stop/start 注入 Redis 瞬断（禁止自定义 shell 命令）
  --isolation-token=令牌      隔离实例令牌；也可用 SAND_PERF_ISOLATION_TOKEN
  --username=账号               真实登录账号；需配合 SAND_PERF_PASSWORD/SAND_PERF_DB_URL
  SAND_PERF_SESSION_COOKIE=token 复用已有 64 位会话 token
  --recovery-timeout=秒       恢复等待上限，默认快档 10 秒、全档 30 秒
  --hold-ms=毫秒              故障保持时长，默认快档 1200、全档 3000
  --only=database,redis,worker 只跑指定演练
  --dry-run                   不访问服务，产出明确标注的形状自测结果

脚本不会擅自启动新数据库/Redis 容器；容器故障注入只作用于显式传入的已有测试容器。
TEXT;
    exit(0);
}

$baseUrl = rtrim((string) ($options['base-url'] ?? 'http://127.0.0.1:8791'), '/');
if (stringValue($options, 'redis-down-cmd') !== null || stringValue($options, 'redis-up-cmd') !== null) {
    fwrite(STDERR, "自定义 redis-down/up 命令已禁用；故障注入只允许 --redis-container 走 docker stop/start 白名单\n");
    exit(2);
}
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
$dbVersion = chaosNormalizeDbVersion($dbType, stringValue($options, 'db-version'));
if (array_key_exists('quick', $options) && array_key_exists('full', $options)) {
    fwrite(STDERR, "--quick 与 --full 只能选择一个\n");
    exit(2);
}
$full = array_key_exists('full', $options);
$mode = $full ? 'full' : 'quick';
$output = (string) ($options['output'] ?? '');
if ($output === '') {
    fwrite(STDERR, "缺少 --output=目录\n");
    exit(2);
}
if (!is_dir($output) && !mkdir($output, 0775, true) && !is_dir($output)) {
    fwrite(STDERR, "无法创建输出目录：{$output}\n");
    exit(2);
}
$recoveryOutput = is_string(getenv('SAND_PERF_RECOVERY_DIR')) && trim((string) getenv('SAND_PERF_RECOVERY_DIR')) !== ''
    ? trim((string) getenv('SAND_PERF_RECOVERY_DIR'))
    : $output;
if (!is_dir($recoveryOutput) && !mkdir($recoveryOutput, 0775, true) && !is_dir($recoveryOutput)) {
    fwrite(STDERR, "无法创建恢复登记目录：{$recoveryOutput}\n");
    exit(2);
}
$recoveryTimeout = boundedInt($options, 'recovery-timeout', $full ? 30 : 10, 1, 300);
$holdMs = boundedInt($options, 'hold-ms', $full ? 3000 : 1200, 100, 60000);
$only = parseOnly((string) ($options['only'] ?? 'database,redis,worker'));
$expected = [];
foreach ($only as $item) {
    $expected[] = match ($item) {
        'database' => 'database_restart',
        'redis' => 'redis_degradation',
        default => 'worker_restart',
    };
}
foreach (['password' => 'SAND_PERF_PASSWORD', 'db-url' => 'SAND_PERF_DB_URL', 'session-cookie' => 'SAND_PERF_SESSION_COOKIE'] as $secretKey => $envName) {
    $envValue = getenv($envName);
    if (is_string($envValue) && $envValue !== '') {
        $options[$secretKey] = $envValue;
    }
}
$port = $endpoint['port'];
$serverRoot = (string) ($options['server-root'] ?? dirname(__DIR__, 2) . '/server');
$isolationToken = stringValue($options, 'isolation-token') ?? (is_string(getenv('SAND_PERF_ISOLATION_TOKEN')) ? (string) getenv('SAND_PERF_ISOLATION_TOKEN') : '');

if (array_key_exists('dry-run', $options)) {
    $raw = ReportGenerator::dryRunChaos();
    $raw['mode'] = 'dry-run';
    $raw['environment']['db_type'] = $dbType;
    if ($dbVersion !== null) {
        $raw['environment']['db_version'] = $dbVersion;
    }
    $raw['environment']['base_url'] = $baseUrl;
    $raw['environment']['port'] = $port;
    writeChaosJson($output . '/chaos-result.json', $raw);
    echo json_encode(['output' => $output, 'dry_run' => true], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

try {
    $needsAuthenticatedProbe = in_array('database', $only, true) || in_array('worker', $only, true);
    $dbUrl = stringValue($options, 'db-url');
    $dbContainer = stringValue($options, 'db-container');
    $redisContainer = stringValue($options, 'redis-container');
    if (in_array('redis', $only, true) && $redisContainer === null) {
        throw new InvalidArgumentException('redis 演练必须显式提供已登记隔离实例的 --redis-container；自定义 shell 命令已禁用');
    }
    $usesDatabase = (in_array('database', $only, true) && $dbContainer === null)
        || ($needsAuthenticatedProbe && stringValue($options, 'session-cookie') === null);
    $isolation = IsolationGuard::verifyRun(
        $baseUrl,
        $serverRoot,
        $isolationToken,
        $usesDatabase ? $dbUrl : null,
        in_array('database', $only, true) ? $dbContainer : null,
        in_array('redis', $only, true) ? $redisContainer : null,
    );
    $cookie = $needsAuthenticatedProbe ? resolveCookie($options, $baseUrl) : '';
    assertChaosBaseline($baseUrl, $cookie, $needsAuthenticatedProbe);
    $environment = [
        'base_url' => $baseUrl,
        'port' => $port,
        'db_type' => $dbType,
        'db_version' => $dbVersion ?? 'unknown',
        'php_cli' => PHP_VERSION,
        'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
        'machine' => php_uname('m'),
        'time_utc' => gmdate('c'),
        'worker_count' => $isolation['worker_count'],
        'isolation_instance' => $isolation['token'],
    ];
    if (($isolation['containers'] ?? []) !== []) {
        $environment['isolation_containers'] = implode(',', array_values($isolation['containers']));
    }
    $drills = [];
    if (in_array('database', $only, true)) {
        $drills['database_restart'] = drillDatabase($baseUrl, $cookie, $options, $recoveryTimeout, $recoveryOutput, $isolation);
    }
    if (in_array('redis', $only, true)) {
        $drills['redis_degradation'] = drillRedis($baseUrl, $options, $recoveryTimeout, $holdMs, $recoveryOutput, $isolation);
    }
    if (in_array('worker', $only, true)) {
        $drills['worker_restart'] = drillWorker($baseUrl, $cookie, $recoveryTimeout, $recoveryOutput, $isolation);
    }
    $raw = [
        'kind' => 'chaos',
        'mode' => $mode,
        'generated_at' => gmdate('c'),
        'environment' => $environment,
        'settings' => ['recovery_timeout' => $recoveryTimeout, 'hold_ms' => $holdMs],
        'expected_drills' => $expected,
        'drills' => $drills,
    ];
    writeChaosJson($output . '/chaos-result.json', $raw);
    $failedDrills = [];
    foreach ($drills as $name => $drill) {
        if (($drill['pass'] ?? false) !== true) {
            $failedDrills[] = (string) $name;
        }
    }
    echo json_encode(['output' => $output, 'drills' => array_keys($drills), 'pass' => $failedDrills === []], JSON_UNESCAPED_SLASHES) . "\n";
    if ($failedDrills !== []) {
        fwrite(STDERR, '故障演练未通过：' . implode(',', $failedDrills) . "\n");
        exit(1);
    }
    exit(0);
} catch (Throwable $error) {
    $raw = [
        'kind' => 'chaos',
        'mode' => $mode,
        'generated_at' => gmdate('c'),
        'environment' => ['base_url' => $baseUrl, 'port' => $port, 'db_type' => $dbType],
        'expected_drills' => $expected,
        'drills' => [],
        'error' => $error::class . ': ' . Redactor::string($error->getMessage()),
    ];
    writeChaosJson($output . '/chaos-result.json', $raw);
    fwrite(STDERR, "故障演练执行失败：" . Redactor::string($error->getMessage()) . "\n");
    exit(1);
}

/** @param array<string,mixed> $options */
function boundedInt(array $options, string $key, int $default, int $min, int $max): int
{
    $value = (int) ($options[$key] ?? $default);
    if ($value < $min || $value > $max) {
        fwrite(STDERR, "--{$key} 必须在 {$min}-{$max} 之间\n");
        exit(2);
    }
    return $value;
}

/** @return list<string> */
function parseOnly(string $raw): array
{
    $items = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $item): bool => $item !== ''));
    if ($items === []) {
        fwrite(STDERR, "--only 不能为空\n");
        exit(2);
    }
    foreach ($items as $item) {
        if (!in_array($item, ['database', 'redis', 'worker'], true)) {
            fwrite(STDERR, "--only 只接受 database,redis,worker；未知：{$item}\n");
            exit(2);
        }
    }
    return array_values(array_unique($items));
}

function chaosNormalizeDbVersion(string $dbType, ?string $version): ?string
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


/** @param array<string,mixed> $options */
function resolveCookie(array $options, string $baseUrl): string
{
    $cookie = $options['session-cookie'] ?? null;
    if (is_string($cookie) && $cookie !== '') {
        if (preg_match('/\A[0-9a-f]{64}\z/i', $cookie) !== 1) {
            throw new InvalidArgumentException('SAND_PERF_SESSION_COOKIE 必须是 64 位十六进制会话 token');
        }
        return strtolower($cookie);
    }
    foreach (['username', 'password', 'db-url'] as $key) {
        if (!is_string($options[$key] ?? null) || $options[$key] === '') {
            throw new InvalidArgumentException('故障演练需要 SAND_PERF_SESSION_COOKIE，或 --username + SAND_PERF_PASSWORD + SAND_PERF_DB_URL 走真实登录');
        }
    }
    $login = AuthLogin::login(
        $baseUrl,
        new DbProbe((string) $options['db-url']),
        (string) $options['username'],
        (string) $options['password'],
        AuthLogin::writeHeaders($baseUrl),
    );

    return $login['cookie'];
}

function assertChaosBaseline(string $baseUrl, string $cookie, bool $needsAuthenticatedProbe): void
{
    $live = HttpClient::request('GET', $baseUrl . '/health/live', [], null, 5.0);
    if (!HttpClient::healthOk($live, 200, 'ok')) {
        throw new RuntimeException('基线 /health/live 不健康，拒绝进入任何故障注入步骤');
    }
    $ready = HttpClient::request('GET', $baseUrl . '/health/ready', [], null, 5.0);
    if (!HttpClient::healthOk($ready, 200, 'ready')) {
        throw new RuntimeException('基线 /health/ready 不健康，拒绝进入任何故障注入步骤');
    }
    if ($needsAuthenticatedProbe) {
        $me = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', ['Cookie' => 'sandadmin_session=' . $cookie], null, 5.0);
        if (!HttpClient::envelopeOk($me)) {
            throw new RuntimeException('基线 /auth/me 不健康，拒绝进入任何故障注入步骤');
        }
    }
}

/** @param array<string,mixed> $options @param array{token:string,master_pid:int,master_identity:string,server_root:string,containers:array<string,string>} $isolation @return array<string,mixed> */
function drillDatabase(string $baseUrl, string $cookie, array $options, int $recoveryTimeout, string $outputDir, array $isolation): array
{
    $isolationInstance = $isolation['token'];
    $headers = ['Cookie' => 'sandadmin_session=' . $cookie];
    $before = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 5.0);
    $beforeOk = HttpClient::envelopeOk($before);
    if (!$beforeOk) {
        return [
            'pass' => false,
            'errors' => ['故障前 /auth/me 基线失败；未注入故障'],
            'action' => 'not_injected',
            'isolation_instance' => $isolationInstance,
            'before' => HttpClient::sample('before_auth_me', $before, false),
            'after' => [],
            'recovery_ms' => null,
            'recovery_marker_retained' => false,
        ];
    }
    $errors = [];
    $action = '';
    $killed = 0;
    $actionCode = 0;
    $dbContainer = stringValue($options, 'db-container');
    $dbUrl = stringValue($options, 'db-url');
    $dbContainerId = $dbContainer !== null ? ($isolation['containers']['database'] ?? null) : null;
    if ($dbContainer !== null && !is_string($dbContainerId)) {
        throw new RuntimeException('数据库容器缺少隔离核验后的唯一 Id，拒绝注入故障');
    }
    if ($dbContainer !== null) {
        $action = 'docker_restart';
        $actionPayload = ['type' => 'docker_restart', 'container_id' => $dbContainerId];
    } else {
        if ($dbUrl === null) {
            throw new InvalidArgumentException('database 演练需要 SAND_PERF_DB_URL；或用 --db-container 指定测试容器');
        }
        $workers = IsolationGuard::boundWorkers($baseUrl, $isolation['server_root'], $isolation['master_pid'], $isolation['master_identity']);
        if ($workers === []) {
            throw new RuntimeException('注入前找不到开场核验的 Webman worker，拒绝切断数据库连接');
        }
        $action = 'terminate_client_connections';
        $actionPayload = ['type' => 'terminate_client_connections'];
    }
    $registry = RecoveryRegistry::register($outputDir, 'database_restart', $actionPayload);
    $registry->persist('fault_injection_started');
    $started = microtime(true);
    if ($dbContainer !== null) {
        $command = WhitelistCommand::dockerContainerAction('restart', (string) $dbContainerId);
        $actionCode = $command['code'];
        if ($actionCode !== 0) {
            $errors[] = '数据库容器重启命令失败：' . implode(' ', array_slice($command['output'], -2));
        }
    } else {
        $workerPids = array_map(static fn (array $worker): int => (int) $worker['pid'], $workers);
        $killed = (new DbProbe((string) $dbUrl))->terminateClientConnections($workerPids);
        if ($killed === 0) {
            $errors[] = '未切断任何已绑定隔离 Worker 的数据库客户端连接，演练没有真实注入故障';
        }
    }

    $recovery = pollAuthRecovery($baseUrl, $cookie, $recoveryTimeout, $started);
    if ($recovery['recovery_ms'] === null) {
        $errors[] = '超过 ' . $recoveryTimeout . ' 秒未恢复';
    }
    if (($recovery['consecutive_successes'] ?? 0) < 3) {
        $errors[] = '恢复后连续成功次数不足 3';
    }
    if (($recovery['server_errors'] ?? 0) > 0) {
        $errors[] = '恢复窗口出现非受控 5xx，可能连接池未安全重连';
    }
    $faultInjected = $dbContainer !== null ? $actionCode === 0 : $killed > 0;
    $recoveryConfirmed = $faultInjected && $recovery['recovery_ms'] !== null && ($recovery['consecutive_successes'] ?? 0) >= 3 && $actionCode === 0;
    if ($recoveryConfirmed) {
        $registry->complete();
    } else {
        $registry->persist('recovery_failed');
    }

    return [
        'pass' => $errors === [] && $recoveryConfirmed,
        'errors' => $errors,
        'action' => $action,
        'action_exit_code' => $actionCode,
        'killed_connections' => $killed,
        'isolation_instance' => $isolationInstance,
        'before' => HttpClient::sample('before_auth_me', $before, $beforeOk),
        'after' => $recovery['samples'],
        'recovery_ms' => $recovery['recovery_ms'],
        'consecutive_successes' => $recovery['consecutive_successes'],
        'server_errors' => $recovery['server_errors'],
        'recovery_marker_retained' => !$recoveryConfirmed,
        'samples' => $recovery['samples'],
    ];
}

/** @param array<string,mixed> $options @param array{token:string,containers:array<string,string>} $isolation @return array<string,mixed> */
function drillRedis(string $baseUrl, array $options, int $recoveryTimeout, int $holdMs, string $outputDir, array $isolation): array
{
    $container = stringValue($options, 'redis-container');
    if ($container === null) {
        throw new InvalidArgumentException('redis 演练必须显式提供 --redis-container；自定义 shell 命令已禁用');
    }
    $isolationInstance = $isolation['token'];
    $containerId = $isolation['containers']['redis'] ?? null;
    if (!is_string($containerId) || $containerId === '') {
        throw new RuntimeException('Redis 容器缺少隔离核验后的唯一 Id，拒绝注入故障');
    }

    $errors = [];
    $pre = HttpClient::request('GET', $baseUrl . '/health/ready', [], null, 5.0);
    $preReady = HttpClient::healthOk($pre, 200, 'ready');
    if (!$preReady) {
        return [
            'pass' => false,
            'errors' => ['故障前 /health/ready 不是 ready；未注入 Redis 故障'],
            'pre_ready' => false,
            'action' => 'not_injected',
            'isolation_instance' => $isolationInstance,
            'before' => HttpClient::sample('before_ready', $pre, false),
            'after' => [],
            'recovery_ms' => null,
            'recovery_marker_retained' => false,
        ];
    }

    $registry = RecoveryRegistry::register($outputDir, 'redis_degradation', ['type' => 'docker_stop_start', 'container_id' => $containerId]);
    $ownerPid = getmypid();
    register_shutdown_function(static function () use ($registry, $containerId, $ownerPid): void {
        if (getmypid() === $ownerPid && is_file($registry->path)) {
            WhitelistCommand::dockerContainerAction('start', $containerId);
        }
    });
    $registry->persist('fault_injection_started');
    $downResult = WhitelistCommand::dockerContainerAction('stop', $containerId);
    $downCode = $downResult['code'];
    $upResult = ['code' => 1, 'output' => []];
    $degraded = false;
    $liveDuring = true;
    $serverErrorDuring = false;
    $degradedSamples = [];
    try {
        usleep($holdMs * 1000);
        $deadline = microtime(true) + min(5, $recoveryTimeout);
        while (microtime(true) < $deadline) {
            $live = HttpClient::request('GET', $baseUrl . '/health/live', [], null, 3.0);
            $ready = HttpClient::request('GET', $baseUrl . '/health/ready', [], null, 3.0);
            $liveOk = HttpClient::healthOk($live, 200, 'ok');
            $readyDegraded = readinessDegraded($ready);
            $uncontrolledServerError = ($ready['status'] >= 500 && $ready['status'] !== 503) || ($live['status'] >= 500);
            $degradedSamples[] = [
                'live_status' => $live['status'],
                'live_error' => $live['error'],
                'live_body_status' => healthBodyStatus($live),
                'ready_status' => $ready['status'],
                'ready_error' => $ready['error'],
                'ready_body_status' => healthBodyStatus($ready),
            ];
            $liveDuring = $liveDuring && $liveOk;
            $serverErrorDuring = $serverErrorDuring || $uncontrolledServerError;
            if ($readyDegraded) {
                $degraded = true;
                break;
            }
            usleep(200000);
        }
    } finally {
        $upResult = WhitelistCommand::dockerContainerAction('start', $containerId);
    }
    if ($downCode !== 0) {
        $errors[] = 'Redis 停用命令失败';
    }
    if (($upResult['code'] ?? 1) !== 0) {
        $errors[] = 'Redis 恢复命令失败';
    }
    if (!$degraded) {
        $errors[] = '故障窗口没有观察到受控降级 ready=503/not_ready';
    }
    if (!$liveDuring) {
        $errors[] = 'Redis 故障期间 /health/live 未保持 200';
    }
    if ($serverErrorDuring) {
        $errors[] = 'Redis 故障期间出现非受控 5xx';
    }

    $started = microtime(true);
    $recoveryMs = null;
    $recoverySamples = [];
    $deadline = $started + $recoveryTimeout;
    while (microtime(true) < $deadline) {
        $ready = HttpClient::request('GET', $baseUrl . '/health/ready', [], null, 3.0);
        $completedAt = microtime(true);
        if ($completedAt > $deadline) {
            break;
        }
        $readyOk = HttpClient::healthOk($ready, 200, 'ready');
        $recoverySamples[] = HttpClient::sample('after_ready_' . (count($recoverySamples) + 1), $ready, $readyOk);
        if ($readyOk) {
            $recoveryMs = (int) round(($completedAt - $started) * 1000);
            break;
        }
        usleep(200000);
    }
    if ($recoveryMs === null) {
        $errors[] = 'Redis 恢复后 /health/ready 超时未回到 ready';
    }
    $recoveryConfirmed = $recoveryMs !== null && ($upResult['code'] ?? 1) === 0;
    if ($recoveryConfirmed) {
        $registry->complete();
    } else {
        $registry->persist('recovery_failed');
    }

    return [
        'pass' => $errors === [] && $recoveryConfirmed,
        'errors' => $errors,
        'pre_ready' => $preReady,
        'isolation_instance' => $isolationInstance,
        'before' => HttpClient::sample('before_ready', $pre, $preReady),
        'after' => $recoverySamples,
        'degraded_ready_observed' => $degraded,
        'degraded_samples' => $degradedSamples,
        'live_during_fault' => $liveDuring,
        'controlled_5xx_only' => !$serverErrorDuring,
        'recovery_ms' => $recoveryMs,
        'recovery_marker_retained' => !$recoveryConfirmed,
        'down_exit_code' => $downCode,
        'up_exit_code' => $upResult['code'] ?? 1,
    ];
}

/** @return array<string,mixed> */
function drillWorker(string $baseUrl, string $cookie, int $recoveryTimeout, string $outputDir, array $isolation): array
{
    $isolationInstance = $isolation['token'];
    $beforeWorkers = IsolationGuard::boundWorkers($baseUrl, $isolation['server_root'], $isolation['master_pid'], $isolation['master_identity']);
    if ($beforeWorkers === []) {
        throw new RuntimeException('找不到本机 Webman worker；worker 演练必须在运行服务的机器上执行');
    }
    $headers = ['Cookie' => 'sandadmin_session=' . $cookie];
    $before = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 5.0);
    $beforeOk = HttpClient::envelopeOk($before);
    if (!$beforeOk) {
        return [
            'pass' => false,
            'errors' => ['kill 前 /auth/me 基线失败；未注入 worker 故障'],
            'action' => 'not_injected',
            'isolation_instance' => $isolationInstance,
            'before' => HttpClient::sample('before_auth_me', $before, false),
            'after' => [],
            'recovery_ms' => null,
            'recovery_marker_retained' => false,
        ];
    }
    if (!function_exists('posix_kill')) {
        throw new RuntimeException('缺少 posix_kill，无法在固定白名单内执行 worker 故障注入');
    }
    $beforeState = responseStateFingerprint($before);
    // 登录与基线请求耗时期间实例可能已更换，kill 前再取一次绑定快照。
    $beforeWorkers = IsolationGuard::boundWorkers($baseUrl, $isolation['server_root'], $isolation['master_pid'], $isolation['master_identity']);
    if ($beforeWorkers === []) {
        throw new RuntimeException('注入前找不到开场核验的 Webman worker，拒绝 kill');
    }
    $victim = (int) $beforeWorkers[0]['pid'];
    $victimIdentity = is_string($beforeWorkers[0]['fingerprint'] ?? null) ? $beforeWorkers[0]['fingerprint'] : null;
    if ($victimIdentity === null) {
        throw new RuntimeException('目标 worker 启动身份不可核验，拒绝 kill');
    }
    $registry = RecoveryRegistry::register($outputDir, 'worker_restart', ['type' => 'worker_sigkill', 'worker_pid' => $victim]);
    $registry->persist('fault_injection_started');
    if (!WorkerProcess::processMatchesFingerprint($victim, $victimIdentity)) {
        $registry->persist('fault_injection_failed');
        throw new RuntimeException('目标 worker 启动身份在 kill 前变化，拒绝发信号');
    }
    $killSent = posix_kill($victim, 9);
    if (!$killSent) {
        $registry->persist('fault_injection_failed');
        throw new RuntimeException('无法 kill 目标 worker：' . $victim);
    }

    $started = microtime(true);
    $deadline = $started + $recoveryTimeout;
    $newPid = null;
    $afterWorkers = [];
    while (microtime(true) < $deadline) {
        $afterWorkers = IsolationGuard::boundWorkers($baseUrl, $isolation['server_root'], $isolation['master_pid'], $isolation['master_identity']);
        $pids = array_map(static fn (array $worker): int => (int) $worker['pid'], $afterWorkers);
        if (!in_array($victim, $pids, true) && count($pids) >= count($beforeWorkers)) {
            foreach ($pids as $pid) {
                if (!in_array($pid, array_map(static fn (array $worker): int => (int) $worker['pid'], $beforeWorkers), true)) {
                    $newPid = $pid;
                    break;
                }
            }
            if ($newPid !== null || count($beforeWorkers) === 1) {
                break;
            }
        }
        usleep(150000);
    }
    $recoveryMs = $newPid !== null ? (int) round((microtime(true) - $started) * 1000) : null;
    $successes = 0;
    $stateConsistent = false;
    $samples = [];
    for ($index = 0; $index < 3; $index++) {
        $response = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 5.0);
        $ok = HttpClient::envelopeOk($response);
        $samples[] = HttpClient::sample('after_auth_me_' . ($index + 1), $response, $ok);
        if ($ok) {
            $successes++;
        }
        if ($index === 0) {
            $stateConsistent = $ok && responseStateFingerprint($response) === $beforeState;
        }
        usleep(120000);
    }
    $errors = [];
    if (!$beforeOk) {
        $errors[] = 'kill 前 /auth/me 基线失败';
    }
    if ($newPid === null) {
        $errors[] = '超过 ' . $recoveryTimeout . ' 秒未观察到新 worker 自动拉起';
    }
    if ($successes < 3) {
        $errors[] = 'worker 恢复后 /auth/me 连续成功不足 3 次';
    }
    if (!$stateConsistent) {
        $errors[] = 'worker 恢复后会话身份状态不一致';
    }
    $recoveryConfirmed = $newPid !== null && $successes >= 3 && $stateConsistent;
    if ($recoveryConfirmed) {
        $registry->complete();
    } else {
        $registry->persist('recovery_failed');
    }

    return [
        'pass' => $errors === [] && $recoveryConfirmed,
        'errors' => $errors,
        'killed_worker_pid' => $victim,
        'new_worker_pid' => $newPid,
        'isolation_instance' => $isolationInstance,
        'before' => HttpClient::sample('before_auth_me', $before, $beforeOk),
        'after' => $samples,
        'recovery_ms' => $recoveryMs,
        'worker_count_before' => count($beforeWorkers),
        'worker_count_after' => count($afterWorkers),
        'consecutive_successes' => $successes,
        'state_consistent' => $stateConsistent,
        'recovery_marker_retained' => !$recoveryConfirmed,
        'samples' => $samples,
    ];
}

/** @return array{recovery_ms:int|null,consecutive_successes:int,server_errors:int,samples:list<array<string,mixed>>} */
function pollAuthRecovery(string $baseUrl, string $cookie, int $timeoutSeconds, float $started): array
{
    $headers = ['Cookie' => 'sandadmin_session=' . $cookie];
    $deadline = $started + $timeoutSeconds;
    $samples = [];
    $serverErrors = 0;
    $recoveryMs = null;
    while (microtime(true) < $deadline) {
        $response = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 4.0);
        $completedAt = microtime(true);
        if ($completedAt > $deadline) {
            break;
        }
        $ok = HttpClient::envelopeOk($response);
        $sample = HttpClient::sample('recovery_auth_me', $response, $ok);
        $sample['offset_ms'] = (int) round(($completedAt - $started) * 1000);
        $samples[] = $sample;
        if ($response['status'] >= 500 && $response['status'] !== 503) {
            $serverErrors++;
        }
        if ($ok) {
            $recoveryMs = (int) round(($completedAt - $started) * 1000);
            break;
        }
        usleep(200000);
    }
    $successes = $recoveryMs === null ? 0 : 1;
    while ($recoveryMs !== null && $successes < 3 && microtime(true) < $deadline) {
        $response = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/me', $headers, null, 4.0);
        $completedAt = microtime(true);
        if ($completedAt > $deadline) {
            break;
        }
        $ok = HttpClient::envelopeOk($response);
        $samples[] = HttpClient::sample('post_recovery_auth_me_' . ($successes + 1), $response, $ok);
        if (!$ok) {
            break;
        }
        $successes++;
        usleep(120000);
    }

    return ['recovery_ms' => $recoveryMs, 'consecutive_successes' => $successes, 'server_errors' => $serverErrors, 'samples' => array_slice($samples, -30)];
}

/** @param array{status:int,body:string,error:string} $response */
function readinessDegraded(array $response): bool
{
    return $response['status'] === 503 && $response['error'] === '' && healthBodyStatus($response) === 'not_ready';
}

/** @param array{body:string} $response */
function healthBodyStatus(array $response): ?string
{
    $decoded = json_decode($response['body'], true);
    $status = is_array($decoded) ? ($decoded['status'] ?? null) : null;

    return is_string($status) ? $status : null;
}

/** @param array{body:string} $response */
function responseStateFingerprint(array $response): string
{
    $decoded = json_decode($response['body'], true);
    $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    foreach (['id', 'user_id', 'username'] as $key) {
        if (array_key_exists($key, $data) && is_scalar($data[$key])) {
            return $key . ':' . (string) $data[$key];
        }
    }

    return 'sha256:' . hash('sha256', $response['body']);
}

/** @param array<string,mixed> $options */
function stringValue(array $options, string $key): ?string
{
    $value = $options[$key] ?? null;
    return is_string($value) && $value !== '' ? $value : null;
}

/** @param array<string,mixed> $data */
function writeChaosJson(string $file, array $data): void
{
    $data = Redactor::data($data);
    if (file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        throw new RuntimeException('无法写入：' . $file);
    }
}
