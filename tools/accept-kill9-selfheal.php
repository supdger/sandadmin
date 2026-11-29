#!/usr/bin/env php
<?php

declare(strict_types=1);

// kill -9 单 web worker 自愈验收：只用 19100-19199 内的 HTTP 与 Channel 端口，
// 只操作本次启动的 webman 主进程及其直接子进程，不做宽泛进程名匹配。
// 用法：php tools/accept-kill9-selfheal.php
// 退出码：0 通过（替代 worker ≤3 秒出现且端口释放），1 验收失败，2 用法/环境错误。

const KILL9_PORT_MIN = 19100;
const KILL9_PORT_MAX = 19199;
const KILL9_RECOVERY_LIMIT_MS = 3000;

function kill9PortInRange(int $port): bool
{
    return $port >= KILL9_PORT_MIN && $port <= KILL9_PORT_MAX;
}

function kill9WebWorkerPort(string $command): ?int
{
    $line = trim($command);
    if (!preg_match('/^WorkerMan: worker process\s+webman\s+http:\/\/0\.0\.0\.0:(\d+)$/', $line, $matches)) {
        return null;
    }

    return (int) $matches[1];
}

function kill9MasterMatches(string $command, string $startFile): bool
{
    $line = trim($command);
    $pattern = '/^WorkerMan: master process\s+start_file=' . preg_quote($startFile, '/') . '$/';

    return preg_match($pattern, $line) === 1;
}

/** @param list<int> $before */
function kill9ReplacementPid(array $before, int $candidate): ?int
{
    return in_array($candidate, $before, true) ? null : $candidate;
}

function kill9ElapsedMs(float $start, float $end): int
{
    return (int) round(($end - $start) * 1000);
}

function kill9ReadPidFile(string $path): ?int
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

function kill9ProcessAlive(int $pid): bool
{
    return $pid > 0 && posix_kill($pid, 0);
}

/**
 * @param list<string> $command
 * @return list<string>
 */
function kill9OutputLines(array $command): array
{
    $pipes = [];
    $process = proc_open(
        $command,
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
    );
    if (!is_resource($process)) {
        return [];
    }
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || $stdout === false) {
        return [];
    }
    if ($stderr !== false && trim($stderr) !== '') {
        return [];
    }

    return array_values(array_filter(explode("\n", $stdout), static fn (string $line): bool => trim($line) !== ''));
}

/** @return list<int> */
function kill9ChildPids(int $masterPid): array
{
    $pids = [];
    foreach (kill9OutputLines(['ps', '-axo', 'pid=,ppid=']) as $line) {
        if (!preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $matches)) {
            continue;
        }
        if ((int) $matches[2] === $masterPid) {
            $pids[] = (int) $matches[1];
        }
    }
    sort($pids);

    return $pids;
}

function kill9CommandLine(int $pid): string
{
    $lines = kill9OutputLines(['ps', '-o', 'command=', '-p', (string) $pid]);

    return trim(implode("\n", $lines));
}

/** @return list<int> */
function kill9WebWorkerPids(int $masterPid, int $port): array
{
    $workers = [];
    foreach (kill9ChildPids($masterPid) as $pid) {
        if (kill9WebWorkerPort(kill9CommandLine($pid)) === $port) {
            $workers[] = $pid;
        }
    }

    return $workers;
}

function kill9PortFree(int $port): bool
{
    if (!kill9PortInRange($port)) {
        return false;
    }
    $socket = @stream_socket_server('tcp://0.0.0.0:' . $port, $errorNumber, $errorText);
    if ($socket === false) {
        return false;
    }
    fclose($socket);

    return true;
}

/** @return array{0: int, 1: int} */
function kill9PickPorts(): array
{
    $free = [];
    for ($port = KILL9_PORT_MIN; $port <= KILL9_PORT_MAX; $port++) {
        if (kill9PortFree($port)) {
            $free[] = $port;
        }
    }
    if (count($free) < 2) {
        throw new RuntimeException('19100-19199 内可用端口不足两个');
    }

    return [$free[0], $free[1]];
}

/** @return array<string, string> */
function kill9Environment(int $httpPort, int $channelPort): array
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
    $environment['SAND_IDGEN_NODE_RANGE'] = '0-1023';
    $environment['SAND_IDGEN_NODE_ID'] = '0';
    $environment['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'] = '10';
    $environment['APP_DEBUG'] = 'false';

    return $environment;
}

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 */
function kill9CommandExit(array $command, string $cwd, array $environment, string $logFile): int
{
    file_put_contents($logFile, "\n$ " . implode(' ', $command) . "\n", FILE_APPEND);
    $pipes = [];
    $process = proc_open(
        $command,
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a'],
        ],
        $pipes,
        $cwd,
        $environment,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('进程启动失败：' . implode(' ', $command));
    }

    return proc_close($process);
}

/** @return array{status: int, body: string}|null */
function kill9HttpGet(int $port, string $path): ?array
{
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorNumber, $errorText, 0.25);
    if ($socket === false) {
        return null;
    }
    stream_set_timeout($socket, 0, 250000);
    $request = "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n";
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

    return ['status' => (int) $matches[1], 'body' => $parts[1] ?? ''];
}

function kill9HttpLiveOk(int $port): bool
{
    $response = kill9HttpGet($port, '/health/live');
    if ($response === null || $response['status'] !== 200) {
        return false;
    }
    $decoded = json_decode(trim($response['body']), true);

    return is_array($decoded) && ($decoded['status'] ?? null) === 'ok';
}

function kill9WaitLive(int $port, float $timeoutSeconds): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        if (kill9HttpLiveOk($port)) {
            return true;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    return false;
}

function kill9WaitMasterPid(string $pidFile, string $startFile, float $timeoutSeconds): ?int
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $pid = kill9ReadPidFile($pidFile);
        if ($pid !== null && kill9ProcessAlive($pid) && kill9MasterMatches(kill9CommandLine($pid), $startFile)) {
            return $pid;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    return null;
}

/**
 * @param list<int> $before
 * @return array{pid: int, elapsed_ms: int}|null
 */
function kill9WaitReplacement(int $masterPid, int $port, array $before, float $startedAt): ?array
{
    $deadline = $startedAt + (KILL9_RECOVERY_LIMIT_MS / 1000);
    do {
        foreach (kill9WebWorkerPids($masterPid, $port) as $candidate) {
            $replacement = kill9ReplacementPid($before, $candidate);
            if ($replacement !== null) {
                return ['pid' => $replacement, 'elapsed_ms' => kill9ElapsedMs($startedAt, microtime(true))];
            }
        }
        usleep(20000);
    } while (microtime(true) < $deadline);

    return null;
}

function kill9PreparePidFile(string $pidFile): void
{
    $pid = kill9ReadPidFile($pidFile);
    if ($pid === null) {
        if (is_file($pidFile)) {
            throw new RuntimeException('webman pid 文件内容不可识别，拒绝接管：' . $pidFile);
        }
        return;
    }
    if (kill9ProcessAlive($pid)) {
        throw new RuntimeException('webman pid 文件仍指向活进程 ' . $pid . '，拒绝接管');
    }
    if (!unlink($pidFile)) {
        throw new RuntimeException('无法清理无进程对应的 webman pid 文件：' . $pidFile);
    }
}

/** @param array<string, string> $environment */
function kill9StopWebman(int $masterPid, string $serverDir, string $startFile, array $environment, string $logFile): bool
{
    if (!kill9ProcessAlive($masterPid) || !kill9MasterMatches(kill9CommandLine($masterPid), $startFile)) {
        return false;
    }
    $exitCode = kill9CommandExit([PHP_BINARY, 'start.php', 'stop'], $serverDir, $environment, $logFile);
    if ($exitCode !== 0) {
        return false;
    }
    $deadline = microtime(true) + 5.0;
    while (kill9ProcessAlive($masterPid) && microtime(true) < $deadline) {
        usleep(50000);
    }

    return !kill9ProcessAlive($masterPid);
}

/** @param list<int> $ports */
function kill9WaitPortsFree(array $ports, float $timeoutSeconds): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $allFree = true;
        foreach ($ports as $port) {
            if (!kill9PortFree($port)) {
                $allFree = false;
                break;
            }
        }
        if ($allFree) {
            return true;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    return false;
}

/** @param list<string> $argv */
function kill9Main(array $argv): int
{
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        echo "用法：php tools/accept-kill9-selfheal.php\n";
        return 0;
    }
    if ($argv !== []) {
        fwrite(STDERR, "用法：php tools/accept-kill9-selfheal.php\n");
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
        fwrite(STDERR, "FAIL server/.env 存在；本验收只覆盖无数据库启动面，拒绝读取本地环境\n");
        return 2;
    }

    $logDir = $serverDir . '/runtime/logs';
    if (!is_dir($logDir) && !mkdir($logDir, 0777, true)) {
        fwrite(STDERR, "FAIL 无法创建日志目录：{$logDir}\n");
        return 2;
    }
    $logFile = tempnam($logDir, 'kill9-selfheal-');
    if ($logFile === false) {
        fwrite(STDERR, "FAIL 无法创建验收日志\n");
        return 2;
    }

    $ports = [];
    $masterPid = null;
    $environment = [];
    $exitCode = 1;
    $pidFile = $serverDir . '/runtime/webman.pid';

    try {
        kill9PreparePidFile($pidFile);
        [$httpPort, $channelPort] = kill9PickPorts();
        $ports = [$httpPort, $channelPort];
        $environment = kill9Environment($httpPort, $channelPort);
        $exit = kill9CommandExit([PHP_BINARY, 'start.php', 'start', '-d'], $serverDir, $environment, $logFile);
        if ($exit !== 0) {
            throw new RuntimeException('webman 启动命令退出码 ' . $exit);
        }
        $masterPid = kill9WaitMasterPid($pidFile, $startFile, 2.0);
        if ($masterPid === null) {
            throw new RuntimeException('未找到本次启动的 webman 主进程');
        }
        if (!kill9WaitLive($httpPort, 10.0)) {
            throw new RuntimeException('/health/live 未就绪');
        }
        $workers = kill9WebWorkerPids($masterPid, $httpPort);
        if (count($workers) < 2) {
            throw new RuntimeException('web worker 数量不足两个，无法做无干扰 kill -9 验收');
        }
        $victim = $workers[0];
        $startedAt = microtime(true);
        if (!posix_kill($victim, 9)) {
            throw new RuntimeException('kill -9 发送失败：worker ' . $victim);
        }
        $replacement = kill9WaitReplacement($masterPid, $httpPort, $workers, $startedAt);
        if ($replacement === null) {
            throw new RuntimeException('替代 web worker 未在 3 秒内出现');
        }
        if (!kill9HttpLiveOk($httpPort)) {
            throw new RuntimeException('替代 worker 出现后 /health/live 不可用');
        }

        printf(
            "PASS kill9_selfheal victim_pid=%d replacement_pid=%d recover_ms=%d http_port=%d channel_port=%d log=%s\n",
            $victim,
            $replacement['pid'],
            $replacement['elapsed_ms'],
            $httpPort,
            $channelPort,
            $logFile,
        );
        $exitCode = 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    }

    $cleanupFailed = false;
    $cleanupPid = $masterPid ?? kill9ReadPidFile($pidFile);
    if ($cleanupPid !== null && $startFile !== false) {
        if (!kill9StopWebman($cleanupPid, $serverDir, $startFile, $environment, $logFile)) {
            fwrite(STDERR, "FAIL webman 停止失败或主进程不属于本次验收\n");
            $cleanupFailed = true;
        }
    }
    if ($ports !== []) {
        if (kill9WaitPortsFree($ports, 5.0)) {
            echo 'INFO ports_released=' . implode(',', $ports) . "\n";
        } else {
            fwrite(STDERR, 'FAIL 端口未释放：' . implode(',', $ports) . "\n");
            $cleanupFailed = true;
        }
    }

    return $cleanupFailed ? 1 : $exitCode;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(kill9Main(array_slice($_SERVER['argv'], 1)));
}
