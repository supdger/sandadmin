#!/usr/bin/env php
<?php

declare(strict_types=1);

// graceful reload / drain 本机验收：只用 19100-19199 端口，只操作本次启动的
// webman master 与本次拉起的验收子进程；禁止宽匹配批量杀进程。
// 用法：php tools/accept-graceful-drain.php
// 退出码：0 通过，1 验收失败，2 用法/环境错误。

const GD_PORT_MIN = 19100;
const GD_PORT_MAX = 19199;

function gdPortInRange(int $port): bool
{
    return $port >= GD_PORT_MIN && $port <= GD_PORT_MAX;
}

function gdPortFree(int $port): bool
{
    if (!gdPortInRange($port)) {
        return false;
    }
    $socket = @stream_socket_server('tcp://0.0.0.0:' . $port, $errorNumber, $errorText);
    if ($socket === false) {
        return false;
    }
    fclose($socket);

    return true;
}

/** @return array{0:int,1:int} */
function gdPickPorts(): array
{
    $free = [];
    for ($port = GD_PORT_MIN; $port <= GD_PORT_MAX; $port++) {
        if (gdPortFree($port)) {
            $free[] = $port;
        }
    }
    if (count($free) < 2) {
        throw new RuntimeException('19100-19199 内可用端口不足两个');
    }

    return [$free[0], $free[1]];
}

/** @return array<string, string> */
function gdEnvironment(int $httpPort, int $channelPort, string $flagFile): array
{
    $path = getenv('PATH');
    $environment = ['PATH' => is_string($path) && $path !== '' ? $path : '/usr/local/bin:/usr/bin:/bin:/opt/homebrew/bin'];
    foreach (['HOME', 'LANG', 'LC_ALL', 'LC_CTYPE', 'TZ'] as $name) {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            $environment[$name] = $value;
        }
    }
    $environment['SANDADMIN_SERVER_PORT'] = (string) $httpPort;
    $environment['SANDADMIN_SERVER_LISTEN'] = 'http://0.0.0.0:' . $httpPort;
    $environment['SANDADMIN_CHANNEL_PORT'] = (string) $channelPort;
    $environment['SANDADMIN_WEB_WORKERS'] = '2';
    $environment['SANDADMIN_TASK_WORKERS'] = '1';
    $environment['SANDADMIN_STREAM_LIMIT'] = '12';
    $environment['SANDADMIN_STREAM_IDLE_SECONDS'] = '60';
    $environment['SANDADMIN_RELEASE_DRAIN_FILE'] = $flagFile;
    $environment['SAND_IDGEN_NODE_RANGE'] = '0-1023';
    $environment['SAND_IDGEN_NODE_ID'] = '0';
    $environment['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'] = '10';
    $environment['APP_DEBUG'] = 'false';
    $environment['SANDADMIN_METRICS_TOKEN'] = bin2hex(random_bytes(16));

    return $environment;
}

/** @param list<string> $command @param array<string, string> $environment */
function gdCommandExit(array $command, string $cwd, array $environment, string $logFile): int
{
    file_put_contents($logFile, "\n$ " . implode(' ', $command) . "\n", FILE_APPEND);
    $pipes = [];
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ], $pipes, $cwd, $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('进程启动失败：' . implode(' ', $command));
    }

    return proc_close($process);
}

/** @return array{status:int,body:string}|null */
function gdHttpGet(int $port, string $path, float $timeout = 0.5, ?string $bearerToken = null): ?array
{
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorNumber, $errorText, $timeout);
    if ($socket === false) {
        return null;
    }
    stream_set_timeout($socket, 1);
    $auth = $bearerToken === null ? '' : "Authorization: Bearer {$bearerToken}\r\n";
    $request = "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n{$auth}Connection: close\r\n\r\n";
    fwrite($socket, $request);
    $raw = '';
    while (!feof($socket) && strlen($raw) < 65536) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    fclose($socket);
    if (!preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $raw, $matches)) {
        return null;
    }
    $parts = explode("\r\n\r\n", $raw, 2);

    return ['status' => (int) $matches[1], 'body' => $parts[1] ?? '', 'head' => $parts[0] ?? ''];
}

/**
 * 同一 keep-alive 连接先打一针业务请求再取指标；HTTP 指标按 worker 进程记账，
 * 新连接可能命中尚未记账的另一个 worker，而同连接必然仍由同一 worker 处理。
 *
 * @return array{first:array{status:int,body:string},second:array{status:int,body:string}}|null
 */
function gdGetSameWorker(int $port, string $firstPath, string $secondPath, ?string $bearerToken = null): ?array
{
    $socket = gdOpenSocket($port);
    if (!is_resource($socket)) {
        return null;
    }
    $firstRequest = "GET {$firstPath} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: keep-alive\r\n\r\n";
    if (@fwrite($socket, $firstRequest) !== strlen($firstRequest)) {
        gdCloseSocket($socket);
        return null;
    }
    $first = gdReadResponse($socket);
    $auth = $bearerToken === null ? '' : "Authorization: Bearer {$bearerToken}\r\n";
    $secondRequest = "GET {$secondPath} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n{$auth}Connection: close\r\n\r\n";
    if ($first === null || @fwrite($socket, $secondRequest) !== strlen($secondRequest)) {
        gdCloseSocket($socket);
        return null;
    }
    $second = gdReadResponse($socket);
    gdCloseSocket($socket);
    if ($second === null) {
        return null;
    }

    return ['first' => $first, 'second' => $second];
}

function gdHttpLiveOk(int $port): bool
{
    $response = gdHttpGet($port, '/health/live');
    if ($response === null || $response['status'] !== 200) {
        return false;
    }
    $decoded = json_decode(trim($response['body']), true);

    return is_array($decoded) && ($decoded['status'] ?? null) === 'ok';
}

function gdWaitLive(int $port, float $timeoutSeconds): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        if (gdHttpLiveOk($port)) {
            return true;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    return false;
}

function gdReadPidFile(string $path): ?int
{
    if (!is_file($path)) {
        return null;
    }
    $content = file_get_contents($path);
    if ($content === false) {
        return null;
    }
    $pid = trim($content);

    return ctype_digit($pid) ? (int) $pid : null;
}

function gdProcessAlive(int $pid): bool
{
    return $pid > 0 && posix_kill($pid, 0);
}

/** @return list<string> */
function gdOutputLines(array $command): array
{
    $pipes = [];
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        return [];
    }
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || $stdout === false || ($stderr !== false && trim($stderr) !== '')) {
        return [];
    }

    return array_values(array_filter(explode("\n", $stdout), static fn (string $line): bool => trim($line) !== ''));
}

/** @return list<int> */
function gdChildPids(int $masterPid): array
{
    $pids = [];
    foreach (gdOutputLines(['ps', '-axo', 'pid=,ppid=']) as $line) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $matches) && (int) $matches[2] === $masterPid) {
            $pids[] = (int) $matches[1];
        }
    }
    sort($pids);

    return $pids;
}

function gdCommandLine(int $pid): string
{
    return trim(implode("\n", gdOutputLines(['ps', '-o', 'command=', '-p', (string) $pid])));
}

function gdMasterMatches(string $command, string $startFile): bool
{
    return preg_match('/^WorkerMan: master process\s+start_file=' . preg_quote($startFile, '/') . '$/', trim($command)) === 1;
}

function gdWebWorkerPort(string $command): ?int
{
    if (!preg_match('/^WorkerMan: worker process\s+webman\s+http:\/\/0\.0\.0\.0:(\d+)$/', trim($command), $matches)) {
        return null;
    }

    return (int) $matches[1];
}

/** @return list<int> */
function gdWebWorkerPids(int $masterPid, int $port): array
{
    $workers = [];
    foreach (gdChildPids($masterPid) as $pid) {
        if (gdWebWorkerPort(gdCommandLine($pid)) === $port) {
            $workers[] = $pid;
        }
    }
    sort($workers);

    return $workers;
}

function gdPreparePidFile(string $pidFile): void
{
    $pid = gdReadPidFile($pidFile);
    if ($pid === null) {
        if (is_file($pidFile)) {
            throw new RuntimeException('webman pid 文件内容不可识别，拒绝接管');
        }
        return;
    }
    if (gdProcessAlive($pid)) {
        throw new RuntimeException('webman pid 文件仍指向活进程，拒绝接管');
    }
    if (!unlink($pidFile)) {
        throw new RuntimeException('无法清理无进程对应的 webman pid 文件');
    }
}

/** @param list<int> $ports */
function gdWaitPortsFree(array $ports, float $timeoutSeconds): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $free = true;
        foreach ($ports as $port) {
            if (!gdPortFree($port)) {
                $free = false;
                break;
            }
        }
        if ($free) {
            return true;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    return false;
}

/** @param array<string, string> $environment */
function gdStopWebman(int $masterPid, string $serverDir, string $startFile, array $environment, string $logFile): bool
{
    if (!gdProcessAlive($masterPid) || !gdMasterMatches(gdCommandLine($masterPid), $startFile)) {
        return false;
    }
    if (gdCommandExit([PHP_BINARY, 'start.php', 'stop'], $serverDir, $environment, $logFile) !== 0) {
        return false;
    }
    $deadline = microtime(true) + 8.0;
    while (gdProcessAlive($masterPid) && microtime(true) < $deadline) {
        usleep(50000);
    }

    return !gdProcessAlive($masterPid);
}

/** @return resource|null */
function gdOpenSocket(int $port): mixed
{
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorNumber, $errorText, 1.0);
    if ($socket === false) {
        return null;
    }
    stream_set_timeout($socket, 5);

    return $socket;
}

/** @param resource $socket @return array{status:int,body:string}|null */
function gdReadResponse(mixed $socket): ?array
{
    $raw = '';
    $headerAt = false;
    while ($headerAt === false && strlen($raw) < 16384) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $raw .= $chunk;
        $headerAt = strpos($raw, "\r\n\r\n");
    }
    if ($headerAt === false) {
        return null;
    }
    $head = substr($raw, 0, $headerAt);
    $body = substr($raw, $headerAt + 4);
    if (!preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $head, $matches)) {
        return null;
    }
    $length = null;
    foreach (explode("\r\n", $head) as $line) {
        if (stripos($line, 'Content-Length:') === 0) {
            $length = (int) trim(substr($line, 15));
        }
    }
    if ($length === null) {
        return null;
    }
    while (strlen($body) < $length) {
        $chunk = fread($socket, min(8192, $length - strlen($body)));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $body .= $chunk;
    }

    return ['status' => (int) $matches[1], 'body' => substr($body, 0, $length)];
}

/** @param resource|null $socket */
function gdCloseSocket(mixed $socket): void
{
    if (is_resource($socket)) {
        fclose($socket);
    }
}

/** 普通 ping 压测子进程：HTTP/1.1 keep-alive，断连只重连重试一次。 */
function gdLoadWorker(int $port, string $outputFile, float $seconds): int
{
    $stats = ['ok' => 0, 'retried' => 0, 'failed' => 0, 'status_5xx' => 0, 'failure_details' => []];
    $socket = null;
    $started = microtime(true);
    $deadline = $started + $seconds;
    while (microtime(true) < $deadline) {
        $response = null;
        $failurePhase = '';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (!is_resource($socket)) {
                gdCloseSocket($socket);
                $socket = gdOpenSocket($port);
                if (!is_resource($socket)) {
                    $failurePhase = 'open' . $attempt;
                }
            }
            if (is_resource($socket)) {
                $request = "GET /api/dev/stream/ping HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: keep-alive\r\n\r\n";
                $written = @fwrite($socket, $request);
                if ($written !== strlen($request)) {
                    $failurePhase = 'write' . $attempt;
                } else {
                    $response = gdReadResponse($socket);
                    if ($response === null) {
                        $failurePhase = 'read' . $attempt;
                    }
                }
            }
            if ($response !== null) {
                break;
            }
            gdCloseSocket($socket);
            $socket = null;
            if ($attempt === 0) {
                $stats['retried']++;
                // 重试仍是一次；稍作退避，避开旧 worker 退出到替换 worker 接流之间的毫秒级窗口。
                usleep(20000);
            }
        }
        if ($response === null) {
            $stats['failed']++;
            if (count($stats['failure_details']) < 8) {
                $stats['failure_details'][] = [
                    'at' => round(microtime(true) - $started, 3),
                    'phase' => $failurePhase,
                ];
            }
        } else {
            $row = json_decode($response['body'], true);
            $valid = $response['status'] === 200 && is_array($row) && ($row['code'] ?? null) === 200;
            if ($response['status'] >= 500 && $response['status'] < 600) {
                $stats['status_5xx']++;
            }
            if ($valid) {
                $stats['ok']++;
            } else {
                $stats['failed']++;
                if (count($stats['failure_details']) < 8) {
                    $stats['failure_details'][] = [
                        'at' => round(microtime(true) - $started, 3),
                        'phase' => 'invalid',
                        'status' => $response['status'],
                        'body' => substr($response['body'], 0, 120),
                    ];
                }
            }
        }
        usleep(50000);
    }
    gdCloseSocket($socket);
    file_put_contents($outputFile, json_encode($stats, JSON_THROW_ON_ERROR));

    return $stats['failed'] === 0 ? 0 : 1;
}

/** SSE 压测子进程：count>0 必须正常 EOF；慢流记录连接结束时刻供 hard cutoff 判定。 */
function gdSseWorker(int $port, string $query, string $outputFile, float $timeoutSeconds): int
{
    $started = microtime(true);
    $result = [
        'demo_events' => 0,
        'error_events' => 0,
        'eof' => false,
        'bytes' => 0,
        'eof_at' => null,
    ];
    $socket = gdOpenSocket($port);
    if (is_resource($socket)) {
        stream_set_timeout($socket, 3);
        $path = '/api/dev/stream/sse?' . $query;
        $request = "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nAccept: text/event-stream\r\n\r\n";
        fwrite($socket, $request);
        $raw = '';
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $chunk = fread($socket, 8192);
            if (is_string($chunk) && $chunk !== '') {
                $raw .= $chunk;
                continue;
            }
            if (feof($socket)) {
                $result['eof'] = true;
                break;
            }
            $meta = stream_get_meta_data($socket);
            // 慢上游可数十秒无事件；读超时只是本轮无数据，终止口径只看整体 deadline。
            if ($chunk === false && ($meta['timed_out'] ?? false) !== true) {
                break;
            }
            usleep(10000);
        }
        fclose($socket);
        $result['bytes'] = strlen($raw);
        $result['demo_events'] = substr_count($raw, 'event: demo');
        $result['error_events'] = substr_count($raw, 'event: error');
        if ($result['eof'] || $raw !== '') {
            $result['eof_at'] = microtime(true);
        }
    }
    $result['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
    file_put_contents($outputFile, json_encode($result, JSON_THROW_ON_ERROR));

    return $result['error_events'] === 0 ? 0 : 1;
}

/** @param list<string> $args @param array<string, string> $environment */
function gdStartProcess(array $args, string $cwd, array $environment, string $logFile): mixed
{
    $pipes = [];
    $process = proc_open($args, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ], $pipes, $cwd, $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('验收子进程启动失败');
    }

    return $process;
}


/** @return array<string, mixed> */
function gdReadResult(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $row = json_decode((string) file_get_contents($file), true);

    return is_array($row) ? $row : [];
}

/**
 * 启动 release-sequence 并轮询 probe/stdout；返回退出码、是否看到 503、reload 信号时刻。
 *
 * @param array<string, string> $environment
 * @return array{exit:int,saw503:bool,reload_at:float|null,output:string}
 */
function gdRunRelease(string $root, int $port, string $flagFile, string $environmentLog, array $environment): array
{
    $command = [
        PHP_BINARY,
        $root . '/tools/release-sequence.php',
        '--server-root=' . $root . '/server',
        '--base-url=http://127.0.0.1:' . $port,
        '--probe-path=/health/release',
        '--flag-file=' . $flagFile,
        '--lb-wait-seconds=1',
        '--ready-timeout-seconds=5',
    ];
    $logOffset = is_file($environmentLog) ? filesize($environmentLog) : 0;
    $logOffset = is_int($logOffset) ? $logOffset : 0;
    $process = gdStartProcess($command, $root . '/server', $environment, $environmentLog);
    $saw503 = false;
    $reloadAt = null;
    $exit = null;
    $deadline = microtime(true) + 90.0;
    while (microtime(true) < $deadline) {
        $probe = gdHttpGet($port, '/health/release', 0.2);
        if (($probe['status'] ?? null) === 503) {
            $saw503 = true;
        }
        $output = is_file($environmentLog) ? (string) file_get_contents($environmentLog) : '';
        $roundOutput = substr($output, $logOffset);
        if ($reloadAt === null && str_contains($roundOutput, 'PASS reload_signaled')) {
            $reloadAt = microtime(true);
        }
        $status = proc_get_status($process);
        if (($status['running'] ?? false) !== true) {
            $exit = is_int($status['exitcode'] ?? null) ? $status['exitcode'] : null;
            break;
        }
        usleep(50000);
    }
    if ($exit === null) {
        proc_terminate($process);
    }
    $closed = proc_close($process);
    $exit = $closed >= 0 ? $closed : ($exit ?? 1);
    $output = is_file($environmentLog) ? (string) file_get_contents($environmentLog) : '';

    return ['exit' => $exit, 'saw503' => $saw503, 'reload_at' => $reloadAt, 'output' => $output];
}


/** dev 验收没有安装库与 .env；legacy JWT 守卫仍要求随机密钥。现场生成仓库忽略的临时配置，结束后删除。 */
function gdEnsureJwtConfig(string $serverDir): ?string
{
    $path = $serverDir . '/config/plugin/tinywan/jwt/app.php';
    if (is_file($path)) {
        return null;
    }
    $template = $serverDir . '/vendor/tinywan/jwt/src/config/plugin/tinywan/jwt/app.php';
    $content = file_get_contents($template);
    if (!is_string($content)) {
        throw new RuntimeException('缺少 tinywan/jwt 配置模板');
    }
    $content = strtr($content, [
        '__JWT_ACCESS_SECRET_KEY__' => bin2hex(random_bytes(32)),
        '__JWT_REFRESH_SECRET_KEY__' => bin2hex(random_bytes(32)),
    ]);
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        throw new RuntimeException('无法创建临时 JWT 配置目录');
    }
    if (file_put_contents($path, $content, LOCK_EX) === false) {
        throw new RuntimeException('无法写入临时 JWT 配置');
    }
    chmod($path, 0600);

    return $path;
}

function gdMain(array $argv): int
{
    if ($argv !== []) {
        fwrite(STDERR, "用法：php tools/accept-graceful-drain.php\n");
        return 2;
    }
    if (!function_exists('posix_kill')) {
        fwrite(STDERR, "FAIL 本验收需要 POSIX kill 支持\n");
        return 2;
    }
    $root = dirname(__DIR__);
    $serverDir = $root . '/server';
    $startFile = realpath($serverDir . '/start.php');
    if ($startFile === false || !is_file($serverDir . '/vendor/autoload.php')) {
        fwrite(STDERR, "FAIL 先在 server/ 执行 composer install\n");
        return 2;
    }
    if (is_file($serverDir . '/.env')) {
        fwrite(STDERR, "FAIL server/.env 存在；本验收拒绝读取本地环境\n");
        return 2;
    }
    if (!is_file($serverDir . '/.sand-dev-build')) {
        fwrite(STDERR, "FAIL 当前不是 dev build，/api/dev/stream/* 不可用\n");
        return 2;
    }

    $logDir = $serverDir . '/runtime/logs';
    if (!is_dir($logDir) && !mkdir($logDir, 0777, true)) {
        fwrite(STDERR, "FAIL 无法创建日志目录\n");
        return 2;
    }
    $logFile = tempnam($logDir, 'graceful-drain-');
    $releaseLog = tempnam($logDir, 'graceful-release-');
    if ($logFile === false || $releaseLog === false) {
        fwrite(STDERR, "FAIL 无法创建验收日志\n");
        return 2;
    }

    $flagFile = $serverDir . '/runtime/release/accept-drain.json';
    @unlink($flagFile);
    @unlink($flagFile . '.lock');
    $ports = [];
    $masterPid = null;
    $hasStartedProcess = false;
    $environment = [];
    $children = [];
    $exitCode = 1;
    $pidFile = $serverDir . '/runtime/webman.pid';
    $jwtFile = null;

    try {
        $jwtFile = gdEnsureJwtConfig($serverDir);
        gdPreparePidFile($pidFile);
        [$httpPort, $channelPort] = gdPickPorts();
        $ports = [$httpPort, $channelPort];
        $environment = gdEnvironment($httpPort, $channelPort, $flagFile);
        $startExit = gdCommandExit([PHP_BINARY, 'start.php', 'start', '-d'], $serverDir, $environment, $logFile);
        if ($startExit !== 0) {
            throw new RuntimeException('webman 启动命令退出码 ' . $startExit);
        }
        $hasStartedProcess = true;
        $deadline = microtime(true) + 3.0;
        do {
            $candidate = gdReadPidFile($pidFile);
            if ($candidate !== null && gdProcessAlive($candidate) && gdMasterMatches(gdCommandLine($candidate), $startFile)) {
                $masterPid = $candidate;
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        if ($masterPid === null) {
            throw new RuntimeException('未找到本次启动的 webman master');
        }
        if (!gdWaitLive($httpPort, 10.0)) {
            throw new RuntimeException('/health/live 未就绪');
        }
        $live = gdHttpGet($httpPort, '/health/live');
        $liveHead = strtolower((string) ($live['head'] ?? ''));
        if (!str_contains($liveHead, 'x-request-id:') || !str_contains($liveHead, 'x-trace-id:')) {
            throw new RuntimeException('健康响应缺少 request/trace 响应头');
        }
        $metricsPair = gdGetSameWorker($httpPort, '/health/live', '/health/metrics', $environment['SANDADMIN_METRICS_TOKEN'] ?? null);
        $metrics = $metricsPair['second'] ?? null;
        $metricsBody = (string) ($metrics['body'] ?? '');
        if (($metrics['status'] ?? null) !== 200 || !str_contains($metricsBody, 'sandadmin_http_requests_total')) {
            throw new RuntimeException('/health/metrics 未导出 HTTP 指标');
        }
        if (str_contains($metricsBody, 'tenant_id') || str_contains($metricsBody, 'user_id')) {
            throw new RuntimeException('/health/metrics 暴露身份标签');
        }
        $ping = gdHttpGet($httpPort, '/api/dev/stream/ping');
        if (($ping['status'] ?? null) !== 200) {
            throw new RuntimeException('dev SSE 端点不可用，拒绝验收');
        }
        $initialProbe = gdHttpGet($httpPort, '/health/release');
        if (($initialProbe['status'] ?? null) !== 200) {
            throw new RuntimeException('/health/release 初始状态不是 200');
        }
        $beforeWorkers = gdWebWorkerPids($masterPid, $httpPort);
        if (count($beforeWorkers) !== 2) {
            throw new RuntimeException('web worker 数不是 2');
        }

        $resultDir = $serverDir . '/runtime/graceful-acceptance';
        if (!is_dir($resultDir) && !mkdir($resultDir, 0700, true)) {
            throw new RuntimeException('无法创建验收结果目录');
        }
        $loadFiles = [];
        for ($i = 0; $i < 4; $i++) {
            $file = $resultDir . '/load-' . $i . '.json';
            @unlink($file);
            $loadFiles[] = $file;
            $children[] = gdStartProcess([PHP_BINARY, __FILE__, '--load-worker', (string) $httpPort, $file, '52'], $root, $environment, $logFile);
        }
        usleep(500000);

        $finiteFiles = [];
        for ($i = 0; $i < 3; $i++) {
            $file = $resultDir . '/finite-' . $i . '.json';
            @unlink($file);
            $finiteFiles[] = $file;
            $children[] = gdStartProcess([
                PHP_BINARY,
                __FILE__,
                '--sse-worker',
                (string) $httpPort,
                'interval_ms=500&slow_ms=1000&count=6',
                $file,
                '20',
            ], $root, $environment, $logFile);
        }
        usleep(300000);

        $first = gdRunRelease($root, $httpPort, $flagFile, $releaseLog, $environment);
        if ($first['exit'] !== 0 || !$first['saw503']) {
            throw new RuntimeException('第一轮 release sequence 失败或未观察到 503');
        }
        $afterWorkers = gdWebWorkerPids($masterPid, $httpPort);
        if (count($afterWorkers) !== 2 || array_intersect($beforeWorkers, $afterWorkers) !== []) {
            throw new RuntimeException('第一轮 web worker 未精确替换');
        }
        $restored = gdHttpGet($httpPort, '/health/release');
        if (($restored['status'] ?? null) !== 200) {
            throw new RuntimeException('第一轮 probe 未恢复 200');
        }

        $streamEvents = 0;
        foreach ($finiteFiles as $index => $file) {
            $deadline = microtime(true) + 15.0;
            while (!is_file($file) && microtime(true) < $deadline) {
                usleep(50000);
            }
            $row = gdReadResult($file);
            if (($row['demo_events'] ?? 0) !== 6 || ($row['error_events'] ?? 1) !== 0 || ($row['eof'] ?? false) !== true) {
                throw new RuntimeException('有限 SSE 第 ' . $index . ' 路未完整收完');
            }
            $streamEvents += 6;
        }

        $slowFile = $resultDir . '/slow.json';
        @unlink($slowFile);
        $children[] = gdStartProcess([
            PHP_BINARY,
            __FILE__,
            '--sse-worker',
            (string) $httpPort,
            'interval_ms=500&slow_ms=300000&count=0',
            $slowFile,
            '48',
        ], $root, $environment, $logFile);
        usleep(500000);
        $second = gdRunRelease($root, $httpPort, $flagFile, $releaseLog, $environment);
        if ($second['exit'] !== 0 || !$second['saw503']) {
            throw new RuntimeException('第二轮 release sequence 失败或未观察到 503');
        }
        $deadline = microtime(true) + 15.0;
        while (!is_file($slowFile) && microtime(true) < $deadline) {
            usleep(50000);
        }
        $slow = gdReadResult($slowFile);
        $reloadAt = $second['reload_at'];
        if ($reloadAt === null || !is_float($slow['eof_at'] ?? null)) {
            throw new RuntimeException('慢 SSE 未记录切断时刻');
        }
        $cutoffMs = (int) round(($slow['eof_at'] - $reloadAt) * 1000);
        if ($cutoffMs < 28000 || $cutoffMs > 35000) {
            throw new RuntimeException('慢 SSE hard cutoff 不在 28-35 秒窗口：' . $cutoffMs);
        }

        $normalOk = 0;
        $normalRetried = 0;
        $normalFailed = 0;
        $normal5xx = 0;
        foreach ($loadFiles as $file) {
            $deadline = microtime(true) + 15.0;
            while (!is_file($file) && microtime(true) < $deadline) {
                usleep(50000);
            }
            $row = gdReadResult($file);
            $normalOk += (int) ($row['ok'] ?? 0);
            $normalRetried += (int) ($row['retried'] ?? 0);
            $normalFailed += (int) ($row['failed'] ?? 0);
            $normal5xx += (int) ($row['status_5xx'] ?? 0);
        }
        if ($normalOk < 50 || $normalFailed !== 0) {
            throw new RuntimeException(sprintf('普通请求压测失败：ok=%d failed=%d', $normalOk, $normalFailed));
        }

        printf("PASS graceful_reload finite_streams=3 stream_events=%d normal_ok=%d normal_retried=%d normal_failed=%d normal_5xx=%d\n", $streamEvents, $normalOk, $normalRetried, $normalFailed, $normal5xx);
        printf("PASS hard_cutoff eof_after_reload_ms=%d normal_failed=%d\n", $cutoffMs, $normalFailed);
        printf("PASS graceful_drain_acceptance http_port=%d channel_port=%d log=%s\n", $httpPort, $channelPort, $logFile);
        $exitCode = 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    }

    foreach ($children as $child) {
        $status = proc_get_status($child);
        if (($status['running'] ?? false) === true) {
            proc_terminate($child);
        }
        proc_close($child);
    }
    $cleanupFailed = false;
    $cleanupPid = $masterPid;
    if ($cleanupPid === null && $hasStartedProcess) {
        $cleanupPid = gdReadPidFile($pidFile);
    }
    if ($cleanupPid !== null && gdStopWebman($cleanupPid, $serverDir, $startFile, $environment, $logFile) === false) {
        fwrite(STDERR, "FAIL webman 停止失败或主进程不属于本次验收\n");
        $cleanupFailed = true;
    }
    if ($ports !== []) {
        if (gdWaitPortsFree($ports, 8.0)) {
            echo 'INFO ports_released=' . implode(',', $ports) . "\n";
        } else {
            fwrite(STDERR, 'FAIL 端口未释放：' . implode(',', $ports) . "\n");
            $cleanupFailed = true;
        }
    }
    @unlink($flagFile);
    @unlink($flagFile . '.lock');
    if (is_string($jwtFile)) {
        @unlink($jwtFile);
    }

    return $cleanupFailed ? 1 : $exitCode;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $args = array_slice($_SERVER['argv'], 1);
    if (($args[0] ?? null) === '--load-worker' && count($args) === 4) {
        exit(gdLoadWorker((int) $args[1], $args[2], (float) $args[3]));
    }
    if (($args[0] ?? null) === '--sse-worker' && count($args) === 5) {
        exit(gdSseWorker((int) $args[1], $args[2], $args[3], (float) $args[4]));
    }
    exit(gdMain($args));
}
