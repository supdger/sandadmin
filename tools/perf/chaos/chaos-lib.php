<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 故障演练共享装配：每个脚本自己启动一次性容器与 Workerman，结束时全部清理。 */

require_once dirname(__DIR__) . '/realdb.php';

/** @return array<string, mixed> */
function chaosStart(string $suite, string $driver, int $port, int $workers, int $items = 2000, int $events = 5000): array
{
    $root = realdbRoot();
    $runId = gmdate('Ymd\THis\Z') . '-' . getmypid();
    $redisName = 'sandchaos-redis-' . $suite . '-' . $runId;
    $dbName = 'sandchaos-db-' . $suite . '-' . $runId;
    $outDir = $root . '/server/runtime/real-db-chaos/' . $runId . '-' . $suite;
    if (!mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        realdbFail('无法创建演练输出目录');
    }
    $serverStarted = false;
    $jwtCreated = null;
    $unlinkFixture = null;
    register_shutdown_function(static function () use ($root, $redisName, $dbName, &$serverStarted, &$jwtCreated, &$unlinkFixture): void {
        if ($serverStarted) {
            realdbShell('cd ' . escapeshellarg($root . '/server') . ' && php start.php stop >/dev/null 2>&1');
        }
        realdbRemoveContainer($dbName);
        realdbRemoveContainer($redisName);
        if ($unlinkFixture instanceof Closure) {
            $unlinkFixture();
        }
        if (is_string($jwtCreated) && is_file($jwtCreated)) {
            unlink($jwtCreated);
        }
    });
    $redisHostPort = $port + 10000;
    realdbStartContainer($redisName, 'redis:7', [], '6379', $redisHostPort);
    $redisPort = realdbContainerPort($redisName, '6379');
    realdbWaitTcp('127.0.0.1', $redisPort, 20);

    $image = $driver === 'mysql84' ? 'mysql:8.4' : 'postgres:15';
    $insidePort = $driver === 'mysql84' ? '3306' : '5432';
    $containerEnv = $driver === 'mysql84'
        ? ['MYSQL_ROOT_PASSWORD' => 'root', 'MYSQL_DATABASE' => 'sandbench', 'MYSQL_USER' => 'sand', 'MYSQL_PASSWORD' => 'sand']
        : ['POSTGRES_USER' => 'sand', 'POSTGRES_PASSWORD' => 'sand', 'POSTGRES_DB' => 'sandbench'];
    realdbStartContainer($dbName, $image, $containerEnv, $insidePort);
    $dbPort = realdbContainerPort($dbName, $insidePort);
    realdbWaitTcp('127.0.0.1', $dbPort, 30);
    chaosWaitDatabase($driver, $dbPort);

    $scheme = $driver === 'mysql84' ? 'mysql' : 'pgsql';
    $migrateCode = realdbCommand(
        ['php', 'server/bin/migrate.php', 'up', '--dsn=' . $scheme . '://sand:sand@127.0.0.1:' . $dbPort . '/sandbench', '--recovery-point=chaos-' . $runId],
        $root,
        ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')],
        $outDir . '/migrate.log',
    );
    if ($migrateCode !== 0) {
        realdbFail('演练库迁移失败');
    }
    $pdo = realdbPdo($driver, $dbPort);
    realdbApplySchema($pdo, $driver);
    realdbSeed($pdo, $driver, $items, $events, $workers);

    $jwtCreated = realdbEnsureJwt($root . '/server');
    $unlinkFixture = realdbLinkFixture($root);
    $env = realdbServerEnv($driver, $dbPort, $redisPort, $port, $port + 1, $workers);
    realdbStartServer($root, $env, $outDir . '/start.log');
    $serverStarted = true;
    realdbWaitHttp('http://127.0.0.1:' . $port . '/health/live', 20);

    return [
        'root' => $root,
        'run_id' => $runId,
        'driver' => $driver,
        'db_name' => $dbName,
        'redis_name' => $redisName,
        'db_port' => $dbPort,
        'redis_port' => $redisPort,
        'port' => $port,
        'base_url' => 'http://127.0.0.1:' . $port,
        'env' => $env,
        'out_dir' => $outDir,
        'pdo' => $pdo,
        'jwt_created' => $jwtCreated,
        'unlink_fixture' => $unlinkFixture,
        'started' => true,
    ];
}

/** @param array<string, mixed> $context */
function chaosStop(array $context): void
{
    if (($context['started'] ?? false) === true) {
        realdbStopServer((string) $context['root'], $context['env'], (string) $context['out_dir'] . '/stop.log');
    }
    realdbRemoveContainer((string) $context['db_name']);
    realdbRemoveContainer((string) $context['redis_name']);
    $unlinkFixture = $context['unlink_fixture'] ?? null;
    if ($unlinkFixture instanceof Closure) {
        $unlinkFixture();
    }
    $jwt = $context['jwt_created'] ?? null;
    if (is_string($jwt) && is_file($jwt)) {
        unlink($jwt);
    }
}

function chaosWaitDatabase(string $driver, int $port): void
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
    realdbFail('演练数据库未就绪');
}

/** @param array<string, mixed> $context @param array<string, mixed> $result */
function chaosWriteResult(array $context, string $name, array $result): void
{
    $file = (string) $context['out_dir'] . '/result.json';
    $result['suite'] = $name;
    $result['time_utc'] = gmdate('c');
    file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    $lines = [
        '# SandAdmin 故障演练报告（' . $name . '）',
        '',
        '- 时间（UTC）：' . $result['time_utc'],
        '- 门禁：' . (($result['pass'] ?? false) === true ? 'PASS' : 'FAIL'),
    ];
    foreach (['requests', 'lost_requests', 'status_5xx'] as $key) {
        if (array_key_exists($key, $result)) {
            $lines[] = '- ' . $key . '：' . (string) $result[$key];
        }
    }
    if (isset($result['memory']) && is_array($result['memory'])) {
        $lines[] = '- RSS 增长：' . (string) ($result['memory']['growth_percent'] ?? '未知') . '%';
    }
    $lines[] = '';
    $lines[] = '机器可读原始结果见同目录 `result.json`。';
    file_put_contents((string) $context['out_dir'] . '/report.md', implode("\n", $lines) . "\n");
    echo (string) $context['out_dir'] . "\n";
    echo (($result['pass'] ?? false) === true ? "PASS\n" : "FAIL\n");
}

/** 后台启动 wrk，返回进程号；输出落盘供完成后解析。 */
function chaosWrkAsync(string $script, string $url, int $threads, int $connections, int $duration, string $outputFile): int
{
    $command = 'wrk -t' . $threads . ' -c' . $connections . ' -d' . $duration . 's --latency -s '
        . escapeshellarg($script) . ' ' . escapeshellarg($url) . ' >' . escapeshellarg($outputFile) . ' 2>&1 & echo $!';
    $result = realdbShell($command);
    $pid = (int) trim($result['stdout']);
    if ($pid <= 0) {
        realdbFail('wrk 后台启动失败');
    }

    return $pid;
}

function chaosWaitPid(int $pid, int $seconds): void
{
    $deadline = time() + $seconds;
    while (time() < $deadline) {
        $result = realdbShell('kill -0 ' . $pid . ' >/dev/null 2>&1');
        if ($result['code'] !== 0) {
            return;
        }
        usleep(200000);
    }
    realdbShell('kill ' . $pid . ' >/dev/null 2>&1');
    realdbFail('后台进程 ' . $pid . ' 超时未结束');
}

/** @return array{status:int,body:string} */
function chaosHttpGet(string $url, array $headers = []): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $lines),
            'timeout' => 5,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return ['status' => $status, 'body' => is_string($body) ? $body : ''];
}

/** @param array<string, mixed> $parsed @return array<string, int> */
function chaosErrorCounts(array $parsed): array
{
    return [
        'connect' => (int) ($parsed['connect_errors'] ?? 0),
        'read' => (int) ($parsed['read_errors'] ?? 0),
        'write' => (int) ($parsed['write_errors'] ?? 0),
        'timeout' => (int) ($parsed['timeout_errors'] ?? 0),
        'status' => (int) ($parsed['status_errors'] ?? 0),
    ];
}

/** @param array<string, int> $errors */
function chaosErrorTotal(array $errors): int
{
    return array_sum($errors);
}

/** 后台启动任意命令，返回进程号。 */
function chaosCommandAsync(string $command, string $outputFile): int
{
    $result = realdbShell($command . ' >' . escapeshellarg($outputFile) . ' 2>&1 & echo $!');
    $pid = (int) trim($result['stdout']);
    if ($pid <= 0) {
        realdbFail('后台命令启动失败');
    }

    return $pid;
}
