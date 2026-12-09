#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/**
 * 无库性能基线编排：只管理本轮创建的测试插件链接与 Workerman 实例。
 * 用法：php tests/perf/perf-baseline.php [--quick] [--duration=秒] [--repeat=次数]
 *       [--workers=数] [--port=端口] [--skip-sse]
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$options = getopt('', ['quick', 'duration::', 'repeat::', 'workers::', 'port::', 'skip-sse', 'threads::', 'help']);
if (isset($options['help'])) {
    echo "php tests/perf/perf-baseline.php [--quick] [--duration=秒] [--repeat=次数] [--workers=数] [--port=端口] [--skip-sse]\n";
    exit(0);
}
$quick = array_key_exists('quick', $options);
$duration = max(1, (int) ($options['duration'] ?? ($quick ? 5 : 30)));
$repeat = max(1, (int) ($options['repeat'] ?? ($quick ? 1 : 3)));
$workers = max(1, (int) ($options['workers'] ?? 1));
$port = max(1024, (int) ($options['port'] ?? 19101));
$channelPort = $port + 1;
$skipSse = array_key_exists('skip-sse', $options);
$threads = max(1, (int) ($options['threads'] ?? 4));
$statusDuration = $quick ? 1 : 3;

$repoRoot = dirname(__DIR__, 2);
$serverRoot = $repoRoot . '/server';
if (!is_file($serverRoot . '/vendor/autoload.php')) {
    fwrite(STDERR, "server/vendor 未安装；先安装依赖再压测\n");
    exit(2);
}
if (trim((string) shell_exec('command -v wrk 2>/dev/null')) === '') {
    fwrite(STDERR, "缺少 wrk；macOS 可执行 brew install wrk 后重跑\n");
    exit(2);
}

$revision = trim((string) shell_exec('git -C ' . escapeshellarg($repoRoot) . ' rev-parse --short HEAD 2>/dev/null'));
if ($revision === '') {
    $revision = 'unknown';
}
$stamp = gmdate('Ymd\THis\Z');
$outDir = $serverRoot . '/runtime/bench/' . $stamp . '-' . $revision;
if (!mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "无法创建输出目录 {$outDir}\n");
    exit(2);
}

$pluginLink = $serverRoot . '/config/plugin/sandbench';
$pluginTarget = '../../tests/Perf/fixture/plugin';
if (file_exists($pluginLink) || is_link($pluginLink)) {
    fwrite(STDERR, "{$pluginLink} 已存在；为避免误删他人文件，本轮退出\n");
    exit(2);
}
if (!symlink($pluginTarget, $pluginLink)) {
    fwrite(STDERR, "无法创建测试插件链接 {$pluginLink}\n");
    exit(2);
}
$createdJwtConfig = false;
try {
    $createdJwtConfig = ensureBenchJwtConfig($serverRoot);
    assertPortFree($port);
    assertPortFree($channelPort);
} catch (Throwable $error) {
    if (is_link($pluginLink) && readlink($pluginLink) === $pluginTarget) {
        unlink($pluginLink);
    }
    if ($createdJwtConfig) {
        unlink($serverRoot . '/config/plugin/tinywan/jwt/app.php');
    }
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    exit(2);
}

$started = false;
$exitCode = 1;

try {
    $baseUrl = 'http://127.0.0.1:' . $port;
    $env = benchEnv($port, $channelPort, $workers);
    file_put_contents($outDir . '/env.json', json_encode(benchFingerprint($env), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

    $start = benchCommand(['php', 'start.php', 'start', '-d'], $serverRoot, $env, $outDir . '/start.log');
    if ($start !== 0) {
        throw new RuntimeException('Workerman 启动失败，详情见 start.log');
    }
    $started = true;
    waitReady($baseUrl . '/health/live', 15);
    $webPids = webWorkerPids($port);
    if (count($webPids) !== $workers) {
        throw new RuntimeException('本轮 web worker 数 ' . count($webPids) . ' 与预期 ' . $workers . ' 不一致');
    }
    $snapshotBefore = workerSnapshot($port);

    $scenarios = benchScenarios();
    $measurements = [];
    foreach ($scenarios as $name => $scenario) {
        $check = benchCheck($baseUrl, $scenario);
        if ($check !== null) {
            throw new RuntimeException($name . ' 预检失败：' . $check);
        }
        $runs = [];
        for ($index = 1; $index <= $repeat; $index++) {
            $script = writeWrkScript($outDir, $name, $scenario);
            $rawFile = $outDir . '/' . $name . '-' . $index . '.txt';
            $command = [
                'wrk',
                '-t' . $threads,
                '-c64',
                '-d' . $duration . 's',
                '--latency',
                '-s',
                $script,
            ];
            $command[] = $baseUrl . $scenario['path'];
            $code = benchCommand($command, $serverRoot, $env, $rawFile);
            if ($code !== 0) {
                throw new RuntimeException($name . ' wrk 执行失败');
            }
            $parsed = parseWrkJson($rawFile);
            $parsed['file'] = basename($rawFile);
            $postcheck = benchCheck($baseUrl, $scenario);
            if ($postcheck !== null) {
                throw new RuntimeException($name . ' 测后复核失败：' . $postcheck);
            }
            $runs[] = $parsed;
        }
        $measurements[$name] = $runs;
    }

    $microFile = $outDir . '/micro.json';
    $microCode = benchCommand(['php', $repoRoot . '/tests/perf/perf-micro.php', $quick ? '1000' : '10000'], $serverRoot, $env, $microFile);
    $micro = $microCode === 0 ? json_decode((string) file_get_contents($microFile), true) : ['error' => 'micro failed'];

    assertNoDatabaseConnections($port);
    $snapshotAfter = workerSnapshot($port);

    $stopMeasure = benchCommand(['php', 'start.php', 'stop'], $serverRoot, $env, $outDir . '/stop-measure.log');
    if ($stopMeasure !== 0) {
        throw new RuntimeException('主测量实例停止失败，不能安全启动精确状态校验实例');
    }
    waitPortFree($port, 10);
    waitPortFree($channelPort, 10);
    $started = false;
    $results = [];
    foreach ($scenarios as $name => $scenario) {
        if ($started) {
            $stopStatus = benchCommand(['php', 'start.php', 'stop'], $serverRoot, $env, $outDir . '/stop-status.log');
            if ($stopStatus !== 0) {
                throw new RuntimeException('上一台精确状态校验实例停止失败');
            }
            waitPortFree($port, 10);
            waitPortFree($channelPort, 10);
            $started = false;
        }
        $startStatus = benchCommand(['php', 'start.php', 'start', '-d'], $serverRoot, $env, $outDir . '/start-status.log');
        if ($startStatus !== 0) {
            throw new RuntimeException('精确状态校验实例启动失败，详情见 start-status.log');
        }
        $started = true;
        waitReady($baseUrl . '/health/live', 15);
        $statusValidation = runStatusValidation($outDir, $name, $scenario, $baseUrl, $serverRoot, $env, $threads, $statusDuration);
        $results[$name] = summarizeRuns($measurements[$name], $statusValidation);
    }

    $sse = null;
    if (!$skipSse) {
        $stop = benchCommand(['php', 'start.php', 'stop'], $serverRoot, $env, $outDir . '/stop-http.log');
        if ($stop !== 0) {
            throw new RuntimeException('HTTP 压测实例停止失败，不能安全切换到单 worker SSE 实例');
        }
        waitPortFree($port, 10);
        waitPortFree($channelPort, 10);
        $started = false;

        $sseEnv = benchEnv($port, $channelPort, 1) + [
            'SANDADMIN_STREAM_LIMIT' => '100',
            'SANDADMIN_STREAM_IDLE_SECONDS' => '10',
        ];
        $startSse = benchCommand(['php', 'start.php', 'start', '-d'], $serverRoot, $sseEnv, $outDir . '/start-sse.log');
        if ($startSse !== 0) {
            throw new RuntimeException('单 worker SSE 实例启动失败，详情见 start-sse.log');
        }
        $started = true;
        waitReady($baseUrl . '/health/live', 15);
        $sseFile = $outDir . '/sse.txt';
        $sseCode = benchCommand(
            ['php', 'tests/stream-load-test.php', '--streams=50', '--slow-ms=5000', '--external=' . $baseUrl],
            $serverRoot,
            $sseEnv,
            $sseFile,
        );
        $sse = ['exit_code' => $sseCode, 'file' => basename($sseFile), 'workers' => 1];
    }

    $gate = evaluateGates($results, $sse);
    file_put_contents($outDir . '/result.json', json_encode([
        'scenarios' => $results,
        'sse' => $sse,
        'micro' => $micro,
        'gate' => $gate,
        'workers_before' => $snapshotBefore,
        'workers_after' => $snapshotAfter,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents($outDir . '/report.md', renderReport($results, $sse, $micro, $gate, $snapshotBefore, $snapshotAfter, $outDir, [
        'duration' => $duration,
        'repeat' => $repeat,
        'workers' => $workers,
        'threads' => $threads,
    ]));
    echo $outDir . "\n";
    echo $gate['pass'] ? "PASS\n" : "FAIL\n";
    $exitCode = $gate['pass'] ? 0 : 1;
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    file_put_contents($outDir . '/failure.txt', $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if ($started) {
        benchCommand(['php', 'start.php', 'stop'], $serverRoot, benchEnv($port, $channelPort, $workers), $outDir . '/stop.log');
    }
    if (is_link($pluginLink) && readlink($pluginLink) === $pluginTarget) {
        unlink($pluginLink);
    }
    if ($createdJwtConfig) {
        unlink($serverRoot . '/config/plugin/tinywan/jwt/app.php');
    }
}

exit($exitCode);

/** @return array<string, string> */
function benchEnv(int $port, int $channelPort, int $workers): array
{
    return [
        'PATH' => (string) getenv('PATH'),
        'HOME' => (string) getenv('HOME'),
        'DB_TYPE' => 'pgsql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
        'DB_CONNECT_TIMEOUT' => '1',
        'DB_NAME' => 'sandbench_no_db',
        'DB_USER' => 'sandbench',
        'DB_PASSWORD' => '',
        'DB_PREFIX' => '',
        'DB_CHARSET' => 'utf8',
        'CACHE_MODE' => 'file',
        'REDIS_HOST' => '127.0.0.1',
        'REDIS_PORT' => '1',
        'REDIS_PASSWORD' => '',
        'REDIS_DB' => '0',
        'SAND_RATE_LIMIT_DRIVER' => 'db',
        'CAPTCHA_MODE' => 'local',
        'FRONTEND_DIR' => '../web/dist',
        'SANDADMIN_SERVER_PORT' => (string) $port,
        'SANDADMIN_SERVER_LISTEN' => 'http://127.0.0.1:' . $port,
        'SANDADMIN_CHANNEL_PORT' => (string) $channelPort,
        'SANDADMIN_WEB_WORKERS' => (string) $workers,
        'SANDADMIN_INSTANCES' => '1',
        'SANDADMIN_BENCH_ROUTES' => '1',
        'SANDADMIN_STREAM_LIMIT' => '100',
        'SANDADMIN_STREAM_IDLE_SECONDS' => '10',
        'APP_ENV' => 'local',
        'APP_DEBUG' => 'false',
        'SAND_IDGEN_NODE_RANGE' => '0-1023',
        'SAND_IDGEN_NODE_ID' => '0',
        'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
        'SAND_WEAK_PASSWORD_PATH' => '',
    ];
}


/** 首次运行生成本机压测专用 JWT 配置；该路径被 gitignore，已有配置绝不覆盖或删除。 */
function ensureBenchJwtConfig(string $serverRoot): bool
{
    $configFile = $serverRoot . '/config/plugin/tinywan/jwt/app.php';
    $existing = is_file($configFile) ? file_get_contents($configFile) : false;
    if (is_string($existing) && !str_contains($existing, '__JWT_ACCESS_SECRET_KEY__')) {
        return false;
    }
    $template = $serverRoot . '/vendor/tinywan/jwt/src/config/plugin/tinywan/jwt/app.php';
    $content = file_get_contents($template);
    if (!is_string($content)) {
        throw new RuntimeException('缺少 tinywan/jwt 配置模板');
    }
    $content = strtr($content, [
        '__JWT_ACCESS_SECRET_KEY__' => bin2hex(random_bytes(32)),
        '__JWT_REFRESH_SECRET_KEY__' => bin2hex(random_bytes(32)),
    ]);
    if (!is_dir(dirname($configFile)) && !mkdir(dirname($configFile), 0775, true) && !is_dir(dirname($configFile))) {
        throw new RuntimeException('无法创建 JWT 配置目录');
    }
    if (file_put_contents($configFile, $content, LOCK_EX) === false) {
        throw new RuntimeException('无法写入本机压测 JWT 配置');
    }
    chmod($configFile, 0600);

    return true;
}

/** @param array<string, string> $env */
function benchCommand(array $command, string $cwd, array $env, string $outputFile): int
{
    $descriptors = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $outputFile, 'ab'],
        2 => ['file', $outputFile, 'ab'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($process)) {
        return 127;
    }

    return proc_close($process);
}


function assertPortFree(int $port): void
{
    $listeners = trim((string) shell_exec('lsof -nP -iTCP:' . $port . ' -sTCP:LISTEN 2>/dev/null'));
    if ($listeners !== '') {
        throw new RuntimeException('端口 ' . $port . ' 已被占用；先停止旧压测服务再重跑');
    }
}


function waitPortFree(int $port, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $listeners = trim((string) shell_exec('lsof -nP -iTCP:' . $port . ' -sTCP:LISTEN 2>/dev/null'));
        if ($listeners === '') {
            return;
        }
        usleep(200000);
    }
    throw new RuntimeException('端口 ' . $port . ' 在 ' . $seconds . ' 秒内未释放');
}

function waitReady(string $url, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $body = httpRequest('GET', $url, [], null, $status);
        if ($status === 200 && is_string($body) && str_contains($body, '"status":"ok"')) {
            return;
        }
        usleep(200000);
    }
    throw new RuntimeException('服务在 ' . $seconds . ' 秒内未就绪');
}

/** @param array<string, string> $headers */
function httpRequest(string $method, string $url, array $headers, ?string $body, ?int &$status): ?string
{
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ': ' . $value;
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'content' => $body ?? '',
            'timeout' => 3,
            'ignore_errors' => true,
        ],
    ]);
    $result = @file_get_contents($url, false, $context);
    $status = null;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return is_string($result) ? $result : null;
}

/** @return array<string, array{method:string,path:string,headers:array<string,string>,body:?string,expect_status:int,expect:string}> */
function benchScenarios(): array
{
    $validBody = json_encode([
        'name' => '压测组织',
        'note' => 'fixed',
        'user_id' => 42,
        'ids' => [1, 2, 3],
        'status' => 'enabled',
        'sort' => 7,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $invalidBody = json_encode([
        'name' => '压测组织',
        'user_id' => 'bad',
        'ids' => [1],
        'status' => 'enabled',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $jsonHeaders = ['Content-Type' => 'application/json'];

    return [
        'empty' => ['method' => 'GET', 'path' => '/api/dev/bench/empty', 'headers' => [], 'body' => null, 'expect_status' => 200, 'expect' => 'exact:ok'],
        'health' => ['method' => 'GET', 'path' => '/health/live', 'headers' => [], 'body' => null, 'expect_status' => 200, 'expect' => 'contains:"status":"ok"'],
        'json' => ['method' => 'GET', 'path' => '/api/dev/bench/json', 'headers' => [], 'body' => null, 'expect_status' => 200, 'expect' => 'json-ok'],
        'auth-pass' => ['method' => 'GET', 'path' => '/api/dev/bench/auth', 'headers' => ['Cookie' => 'sandadmin_session=bench-session-token'], 'body' => null, 'expect_status' => 200, 'expect' => 'exact:ok'],
        'auth-reject' => ['method' => 'GET', 'path' => '/api/dev/bench/auth', 'headers' => [], 'body' => null, 'expect_status' => 401, 'expect' => 'json-error'],
        'validate-valid' => ['method' => 'POST', 'path' => '/api/dev/bench/validate', 'headers' => $jsonHeaders, 'body' => $validBody, 'expect_status' => 200, 'expect' => 'json-ok'],
        'validate-invalid' => ['method' => 'POST', 'path' => '/api/dev/bench/validate', 'headers' => $jsonHeaders, 'body' => $invalidBody, 'expect_status' => 422, 'expect' => 'json-error'],
        'write-state' => ['method' => 'POST', 'path' => '/api/dev/bench/write', 'headers' => $jsonHeaders, 'body' => '{}', 'expect_status' => 200, 'expect' => 'json-ok'],
        'cache-read' => ['method' => 'GET', 'path' => '/api/dev/bench/cache-read', 'headers' => [], 'body' => null, 'expect_status' => 200, 'expect' => 'json-ok'],
        'item' => ['method' => 'GET', 'path' => '/api/dev/bench/items/42', 'headers' => [], 'body' => null, 'expect_status' => 200, 'expect' => 'json-ok'],
        'plugin' => ['method' => 'GET', 'path' => '/core/dev-login/available', 'headers' => [], 'body' => null, 'expect_status' => 200, 'expect' => 'json-available'],
    ];
}

/** @param array{method:string,path:string,headers:array<string,string>,body:?string,expect_status:int,expect:string} $scenario */
function benchCheck(string $baseUrl, array $scenario): ?string
{
    $body = httpRequest($scenario['method'], $baseUrl . $scenario['path'], $scenario['headers'], $scenario['body'], $status);
    if ($status !== $scenario['expect_status']) {
        return '状态 ' . var_export($status, true) . '，预期 ' . $scenario['expect_status'];
    }
    if (!is_string($body)) {
        return '响应不可读';
    }
    return match ($scenario['expect']) {
        'exact:ok' => $body === 'ok' ? null : '响应体不是 ok',
        'contains:"status":"ok"' => str_contains($body, '"status":"ok"') ? null : '健康响应缺少 status=ok',
        'json-ok' => str_contains($body, '"code":"OK"') ? null : '成功响应缺少 code=OK',
        'json-error' => str_contains($body, '"request_id"') ? null : '错误响应缺少 request_id',
        'json-available' => str_contains($body, 'available') ? null : '插件响应缺少 available',
        default => '未知预检类型',
    };
}

/** @param array{method:string,body:?string} $scenario */
function writeWrkScript(string $outDir, string $name, array $scenario): string
{
    return writeWrkScenarioScript($outDir, 'wrk-' . $name . '.lua', 'perf-wrk-report.lua', $scenario);
}

/** @param array{method:string,body:?string,expect_status:int} $scenario */
function writeWrkStatusScript(string $outDir, string $name, array $scenario): string
{
    return writeWrkScenarioScript(
        $outDir,
        'wrk-status-' . $name . '.lua',
        'perf-wrk-status.lua',
        $scenario,
        'expected_status = ' . (int) $scenario['expect_status'] . "\n",
    );
}

/** @param array{method:string,body:?string,headers?:array<string,string>} $scenario */
function writeWrkScenarioScript(string $outDir, string $fileName, string $templateName, array $scenario, string $extraPrefix = ''): string
{
    $base = file_get_contents(__DIR__ . '/' . $templateName);
    if (!is_string($base)) {
        throw new RuntimeException('缺少 ' . $templateName);
    }
    $prefix = $extraPrefix;
    foreach (($scenario['headers'] ?? []) as $header => $value) {
        $prefix .= 'wrk.headers[' . luaString($header) . '] = ' . luaString($value) . "\n";
    }
    if ($scenario['method'] !== 'GET' || $scenario['body'] !== null) {
        $prefix .= 'wrk.method = ' . luaString($scenario['method']) . "\n"
            . 'wrk.body = ' . luaString((string) $scenario['body']) . "\n";
    }
    $file = $outDir . '/' . $fileName;
    file_put_contents($file, $prefix . $base);

    return $file;
}

/** @param array{method:string,path:string,headers:array<string,string>,body:?string,expect_status:int,expect:string} $scenario @param array<string,string> $env @return array<string,mixed> */
function runStatusValidation(string $outDir, string $name, array $scenario, string $baseUrl, string $serverRoot, array $env, int $threads, int $duration): array
{
    $script = writeWrkStatusScript($outDir, $name, $scenario);
    $rawFile = $outDir . '/' . $name . '-status.txt';
    $command = [
        'wrk',
        '-t' . $threads,
        '-c64',
        '-d' . $duration . 's',
        '-s',
        $script,
        $baseUrl . $scenario['path'],
    ];
    $code = benchCommand($command, $serverRoot, $env, $rawFile);
    if ($code !== 0) {
        throw new RuntimeException($name . ' 精确状态校验 wrk 执行失败');
    }
    $parsed = parseWrkJson($rawFile);
    $counts = [];
    foreach (($parsed['status_counts'] ?? []) as $key => $count) {
        if (preg_match('/^s(\d+)$/', (string) $key, $match) === 1) {
            $counts[(int) $match[1]] = (int) $count;
        }
    }
    ksort($counts);
    $responses = array_sum($counts);
    if ($responses <= 0) {
        throw new RuntimeException($name . ' 精确状态校验没有完成响应');
    }
    if ($responses !== (int) $parsed['requests'] || $responses !== (int) $parsed['status_count_total']) {
        throw new RuntimeException($name . ' 精确状态计数与 wrk 完成请求数不一致');
    }
    $seconds = max(1, (int) $parsed['duration_us']) / 1000000;

    return [
        'duration_us' => (int) $parsed['duration_us'],
        'expected_responses' => (int) $parsed['expected_responses'],
        'file' => basename($rawFile),
        'requests' => (int) $parsed['requests'],
        'responses' => $responses,
        'status_counts' => $counts,
        'unexpected_responses' => (int) $parsed['unexpected_responses'],
        'validation_qps' => round($responses / $seconds, 2),
    ];
}

function luaString(string $value): string
{
    return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n']) . '"';
}

/** @return array<string, mixed> */
function parseWrkJson(string $file): array
{
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        throw new RuntimeException('无法读取 ' . $file);
    }
    foreach (array_reverse($lines) as $line) {
        if (str_starts_with(trim($line), '{')) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
    }
    throw new RuntimeException('wrk 输出缺少 JSON：' . $file);
}

/** @param list<array<string, mixed>> $runs @param array<string, mixed> $statusValidation */
function summarizeRuns(array $runs, array $statusValidation): array
{
    $rates = [];
    $p50s = [];
    $p99s = [];
    $errors = 0;
    $requests = 0;
    foreach ($runs as $run) {
        $requests += (int) $run['requests'];
        $seconds = max(1, (int) $run['duration_us']) / 1000000;
        $rates[] = ((int) $run['requests']) / $seconds;
        $p50s[] = (float) $run['latency_p50_us'];
        $p99s[] = (float) $run['latency_p99_us'];
        $errors += (int) $run['connect_errors'] + (int) $run['read_errors'] + (int) $run['write_errors'] + (int) $run['timeout_errors'];
    }
    $validationResponses = (int) $statusValidation['responses'];
    $wrongStatus = (int) $statusValidation['unexpected_responses'];
    sort($rates);
    sort($p50s);
    sort($p99s);
    $middle = $rates[intdiv(count($rates) - 1, 2)];

    return [
        'p50_us_median' => round($p50s[intdiv(count($p50s) - 1, 2)], 0),
        'p99_us_median' => round($p99s[intdiv(count($p99s) - 1, 2)], 0),
        'runs' => $runs,
        'qps_median' => round($middle, 2),
        'qps_min' => round(min($rates), 2),
        'qps_max' => round(max($rates), 2),
        'errors' => $errors,
        'wrong_status' => $wrongStatus,
        'requests' => $requests,
        'transport_errors_per_100k' => $requests > 0 ? round($errors / $requests * 100000, 2) : null,
        'wrong_status_rate' => $validationResponses > 0 ? round($wrongStatus / $validationResponses, 6) : null,
        'status_validation' => $statusValidation,
    ];
}

function assertNoDatabaseConnections(int $port): void
{
    $pids = webWorkerPids($port);
    if ($pids === []) {
        throw new RuntimeException('找不到本轮 web worker');
    }
    foreach ($pids as $pid) {
        $rows = (string) shell_exec('lsof -nP -a -p ' . (int) $pid . ' -i 2>/dev/null');
        if (preg_match('/:(1|5432|3306|6379)\b/', $rows) === 1) {
            throw new RuntimeException('web worker ' . $pid . ' 出现数据库/Redis 连接');
        }
    }
}

/** @return list<int> */
function webWorkerPids(int $port): array
{
    $rows = explode("\n", (string) shell_exec('ps -axo pid=,args= 2>/dev/null'));
    $pids = [];
    foreach ($rows as $row) {
        if (preg_match('/^\s*(\d+)\s+WorkerMan: worker process\s+webman\s+http:\/\/127\.0\.0\.1:' . $port . '\b/', $row, $match) === 1) {
            $pids[] = (int) $match[1];
        }
    }

    return $pids;
}

/** @param array<string, mixed> $results */
function evaluateGates(array $results, ?array $sse): array
{
    $failures = [];
    foreach ($results as $name => $result) {
        if ((int) $result['wrong_status'] !== 0) {
            $failures[] = $name . ' 存在非预期 HTTP 状态';
        }
    }
    if ($sse !== null && (int) $sse['exit_code'] !== 0) {
        $failures[] = 'SSE 负载验证失败';
    }

    return ['pass' => $failures === [], 'failures' => $failures];
}

/** @return list<array{pid:int,rss_kb:int,cpu:string}> */
function workerSnapshot(int $port): array
{
    $rows = explode("\n", (string) shell_exec('ps -axo pid=,rss=,%cpu=,args= 2>/dev/null'));
    $workers = [];
    foreach ($rows as $row) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\S+)\s+WorkerMan: worker process\s+webman\s+http:\/\/127\.0\.0\.1:' . $port . '\b/', $row, $match) === 1) {
            $workers[] = ['pid' => (int) $match[1], 'rss_kb' => (int) $match[2], 'cpu' => $match[3]];
        }
    }

    return $workers;
}

/** @param array<string, string> $env @return array<string, mixed> */
function benchFingerprint(array $env): array
{
    return [
        'machine' => trim((string) shell_exec('uname -m')),
        'os' => PHP_OS_FAMILY . ' ' . trim((string) shell_exec('uname -sr')),
        'php' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'workers' => $env['SANDADMIN_WEB_WORKERS'],
        'web_max_requests' => 'framework default: see server/config/stream.php',
        'event_extension' => extension_loaded('event'),
        'opcache_extension' => extension_loaded('Zend OPcache'),
        'opcache_enable_cli' => ini_get('opcache.enable_cli'),
        'opcache_jit' => ini_get('opcache.jit'),
        'php_memory_limit' => ini_get('memory_limit'),
        'ulimit_n' => trim((string) shell_exec('ulimit -n 2>/dev/null')),
        'time_utc' => gmdate('c'),
    ];
}

/** @param list<array{pid:int,rss_kb:int,cpu:string}> $workers */
function workerSummaryLine(array $workers): string
{
    if ($workers === []) {
        return '未找到 web worker';
    }
    $total = 0;
    $max = 0;
    foreach ($workers as $worker) {
        $total += (int) $worker['rss_kb'];
        $max = max($max, (int) $worker['rss_kb']);
    }

    return count($workers) . ' 个进程，RSS 合计 ' . round($total / 1024, 1) . ' MiB，单进程最大 ' . round($max / 1024, 1) . ' MiB';
}

/** @param array<string, mixed> $results @param array{duration:int,repeat:int,workers:int,threads:int} $settings */
function renderReport(array $results, ?array $sse, array $micro, array $gate, array $snapshotBefore, array $snapshotAfter, string $outDir, array $settings): string
{
    $lines = [
        '# SandAdmin 无库性能基线报告',
        '',
        '本报告由 `tests/perf/perf-baseline.php` 生成。数字只代表本机回环环境，不能换算生产容量。',
        '',
        '- 输出目录：`' . $outDir . '`',
        '- worker 数：' . $settings['workers'] . '；单场景时长：' . $settings['duration'] . ' 秒；重复：' . $settings['repeat'] . ' 次；进程回收：框架默认配置（本夹具不改运行时）',
        '- 门禁：' . ($gate['pass'] ? 'PASS' : 'FAIL：' . implode('；', $gate['failures'])),
        '',
        '| 场景 | QPS 中位 | QPS 最小 | QPS 最大 | P50 μs | P99 μs | 传输错误/10万请求 | 精确非预期状态率 |',
        '| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |',
    ];
    foreach ($results as $name => $result) {
        $lines[] = '| ' . $name . ' | ' . $result['qps_median'] . ' | ' . $result['qps_min'] . ' | ' . $result['qps_max'] . ' | ' . $result['p50_us_median'] . ' | ' . $result['p99_us_median'] . ' | ' . $result['transport_errors_per_100k'] . ' | ' . $result['wrong_status_rate'] . ' |';
    }
    $lines[] = '';
    $lines[] = '精确非预期状态率来自每场景单独的短时长状态校验轮；QPS 与延迟来自未启用 wrk response hook 的主测量轮。';
    $lines[] = '';
    $lines[] = '## 精确状态校验';
    $lines[] = '| 场景 | 校验完成响应数 | 状态分布 | 非预期数 |';
    $lines[] = '| --- | ---: | --- | ---: |';
    foreach ($results as $name => $result) {
        $parts = [];
        foreach (($result['status_validation']['status_counts'] ?? []) as $status => $count) {
            $parts[] = $status . ':' . $count;
        }
        $lines[] = '| ' . $name . ' | ' . $result['status_validation']['responses'] . ' | ' . implode('，', $parts) . ' | ' . $result['wrong_status'] . ' |';
    }
    $lines[] = '';
    $lines[] = '## 进程内微基准（只用于归因，不是 HTTP QPS）';
    $lines[] = '| 项目 | 中位 ns/op | P99 ns/op |';
    $lines[] = '| --- | ---: | ---: |';
    foreach (($micro['results'] ?? []) as $name => $item) {
        $lines[] = '| ' . $name . ' | ' . $item['median_ns'] . ' | ' . $item['p99_ns'] . ' |';
    }
    $lines[] = '';
    $lines[] = '## SSE';
    $lines[] = $sse === null ? '未运行。' : '退出码 ' . $sse['exit_code'] . '；独立 1 个 web worker 实例，原始输出见 `' . $sse['file'] . '`。';
    $lines[] = '';
    $lines[] = '## web worker 资源快照';
    $lines[] = '压测前：' . workerSummaryLine($snapshotBefore);
    foreach ($snapshotBefore as $worker) {
        $lines[] = '- before pid ' . $worker['pid'] . '：RSS ' . round($worker['rss_kb'] / 1024, 1) . ' MiB，CPU ' . $worker['cpu'] . '%';
    }
    $lines[] = '主测量后、精确状态校验前：' . workerSummaryLine($snapshotAfter);
    foreach ($snapshotAfter as $worker) {
        $lines[] = '- after pid ' . $worker['pid'] . '：RSS ' . round($worker['rss_kb'] / 1024, 1) . ' MiB，CPU ' . $worker['cpu'] . '%';
    }
    $lines[] = '';
    $lines[] = '## 固定限制';
    $lines[] = '- 本机无 event 扩展时 Workerman 使用 Select 事件循环，高并发读数系统性偏低。';
    $lines[] = '- 压测端和服务端同机，客户端可能先成为瓶颈；进入正式结论前必须做线程加倍复测。';
    $lines[] = '- 无库基线不包含会话存储、数据库、Redis、TLS、外呼与真实业务写入。';
    $lines[] = '- 鉴权场景只测真实 AuthMiddleware 加内存夹具的成本下限。';
    $lines[] = '- 传输错误/10万请求是把 wrk socket/timeout 错误数折算到已完成请求数上的可比口径，不是服务端返回的失败率；非预期状态率由独立 `*-status.txt` 校验轮逐响应精确计数，该校验轮不用于 QPS/P50/P99。';
    $lines[] = '- web 进程按框架默认 max_requests=10000 平滑回收；本夹具不改运行时配置，回收造成的连接层抖动会如实进入传输错误列。精确状态校验每个场景重启一次干净实例，只校验响应状态，不把累计请求触发的回收窗口混入状态计数。';
    $lines[] = '';

    return implode("\n", $lines);
}
