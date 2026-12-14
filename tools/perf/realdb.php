<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 真实库压测共享编排函数；只服务 tools/perf 与 benchmarks 夹具。 */

function realdbRoot(): string
{
    return dirname(__DIR__, 2);
}

/** @return array<string, mixed> */
function realdbOptions(array $argv, array $defaults = []): array
{
    $result = $defaults;
    foreach (array_slice($argv, 1) as $arg) {
        if (!is_string($arg) || !str_starts_with($arg, '--')) {
            continue;
        }
        $part = substr($arg, 2);
        $pieces = explode('=', $part, 2);
        $result[$pieces[0]] = $pieces[1] ?? true;
    }

    return $result;
}

function realdbFail(string $message): never
{
    throw new RuntimeException($message);
}

/** @param array<string, string> $env */
function realdbCommand(array $command, string $cwd, array $env = [], ?string $outputFile = null): int
{
    $descriptors = [
        0 => ['file', '/dev/null', 'r'],
        1 => $outputFile === null ? STDOUT : ['file', $outputFile, 'ab'],
        2 => $outputFile === null ? STDERR : ['file', $outputFile, 'ab'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $env === [] ? null : $env);
    if (!is_resource($process)) {
        return 127;
    }

    return proc_close($process);
}

/** @return array{code:int,stdout:string,stderr:string} */
function realdbShell(string $command): array
{
    $stdoutFile = tempnam(sys_get_temp_dir(), 'realdb-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'realdb-err-');
    if (!is_string($stdoutFile) || !is_string($stderrFile)) {
        realdbFail('无法创建临时输出文件');
    }
    $code = 0;
    exec($command . ' >' . escapeshellarg($stdoutFile) . ' 2>' . escapeshellarg($stderrFile), $unused, $code);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    unlink($stdoutFile);
    unlink($stderrFile);

    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

function realdbRequireTool(string $name): void
{
    $result = realdbShell('command -v ' . escapeshellarg($name) . ' 2>/dev/null');
    if (trim($result['stdout']) === '') {
        realdbFail('缺少工具 ' . $name);
    }
}

function realdbRemoveContainer(string $name): void
{
    realdbShell('docker rm -f ' . escapeshellarg($name) . ' >/dev/null 2>&1');
}

/** @param array<string, string> $env */
function realdbStartContainer(string $name, string $image, array $env, string $insidePort, int $hostPort = 0): void
{
    realdbRemoveContainer($name);
    $inspect = realdbShell('docker image inspect ' . escapeshellarg($image) . ' >/dev/null 2>&1');
    if ($inspect['code'] !== 0) {
        $pull = realdbShell('docker pull ' . escapeshellarg($image));
        if ($pull['code'] !== 0) {
            realdbFail('镜像拉取失败 ' . $image . '：' . trim($pull['stderr']));
        }
    }
    $command = 'docker run -d --name ' . escapeshellarg($name);
    foreach ($env as $key => $value) {
        $command .= ' -e ' . escapeshellarg($key . '=' . $value);
    }
    $publish = $hostPort > 0 ? '127.0.0.1:' . $hostPort . ':' . $insidePort : '127.0.0.1::' . $insidePort;
    $command .= ' -p ' . escapeshellarg($publish) . ' ' . escapeshellarg($image);
    $run = realdbShell($command);
    if ($run['code'] !== 0) {
        realdbFail('容器启动失败 ' . $name . '：' . trim($run['stderr']));
    }
}

function realdbContainerPort(string $name, string $insidePort): int
{
    $result = realdbShell('docker port ' . escapeshellarg($name) . ' ' . escapeshellarg($insidePort));
    if ($result['code'] !== 0 || preg_match('/:(\d+)\s*$/', trim($result['stdout']), $match) !== 1) {
        realdbFail('无法读取容器端口 ' . $name);
    }

    return (int) $match[1];
}

function realdbWaitTcp(string $host, int $port, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $socket = @fsockopen($host, $port, $errno, $errstr, 0.3);
        if (is_resource($socket)) {
            fclose($socket);

            return;
        }
        usleep(200000);
    }
    realdbFail('端口 ' . $host . ':' . $port . ' 未在 ' . $seconds . ' 秒内开放');
}

/** @param array<string, string> $env */
function realdbServerEnv(string $driver, int $dbPort, int $redisPort, int $port, int $channelPort, int $workers): array
{
    return [
        'PATH' => (string) getenv('PATH'),
        'HOME' => (string) getenv('HOME'),
        'DB_TYPE' => $driver === 'mysql84' ? 'mysql' : 'pgsql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => (string) $dbPort,
        'DB_CONNECT_TIMEOUT' => '2',
        'DB_NAME' => 'sandbench',
        'DB_USER' => 'sand',
        'DB_PASSWORD' => 'sand',
        'DB_PREFIX' => '',
        'DB_CHARSET' => $driver === 'mysql84' ? 'utf8mb4' : 'utf8',
        'CACHE_MODE' => 'redis',
        'REDIS_HOST' => '127.0.0.1',
        'REDIS_PORT' => (string) $redisPort,
        'REDIS_PASSWORD' => '',
        'REDIS_DB' => '0',
        'SAND_RATE_LIMIT_DRIVER' => 'redis',
        'CAPTCHA_MODE' => 'local',
        'FRONTEND_DIR' => '../web/dist',
        'SANDADMIN_SERVER_PORT' => (string) $port,
        'SANDADMIN_SERVER_LISTEN' => 'http://127.0.0.1:' . $port,
        'SANDADMIN_CHANNEL_PORT' => (string) $channelPort,
        'SANDADMIN_WEB_WORKERS' => (string) $workers,
        'SANDADMIN_TASK_WORKERS' => '1',
        'SANDADMIN_INSTANCES' => '1',
        'SANDADMIN_REAL_BENCH_ROUTES' => '1',
        'APP_ENV' => 'local',
        'APP_DEBUG' => 'false',
        'SAND_IDGEN_NODE_RANGE' => '0-1023',
        'SAND_BENCH_PARTITIONS' => (string) $workers,
        'SAND_IDGEN_NODE_ID' => '0',
        'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
        'SAND_WEAK_PASSWORD_PATH' => '',
    ];
}

function realdbPdo(string $driver, int $port): PDO
{
    $dsn = $driver === 'mysql84'
        ? 'mysql:host=127.0.0.1;port=' . $port . ';dbname=sandbench;charset=utf8mb4'
        : 'pgsql:host=127.0.0.1;port=' . $port . ';dbname=sandbench';
    try {
        return new PDO($dsn, 'sand', 'sand', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $error) {
        throw new RuntimeException('数据库连接失败：' . $error->getMessage(), 0, $error);
    }
}

function realdbApplySchema(PDO $pdo, string $driver): void
{
    $file = realdbRoot() . '/benchmarks/schema/' . ($driver === 'mysql84' ? 'mysql.sql' : 'pgsql.sql');
    $sql = file_get_contents($file);
    if (!is_string($sql)) {
        realdbFail('无法读取压测结构 ' . $file);
    }
    $lines = [];
    foreach (explode("\n", $sql) as $line) {
        if (!str_starts_with(trim($line), '--')) {
            $lines[] = $line;
        }
    }
    foreach (array_filter(array_map('trim', explode(";\n", implode("\n", $lines)))) as $statement) {
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

function realdbExecBatch(PDO $pdo, string $sql, array $rows, int $width): void
{
    $chunkSize = max(1, intdiv(1000, $width));
    foreach (array_chunk($rows, $chunkSize) as $chunk) {
        $marks = [];
        $params = [];
        foreach ($chunk as $row) {
            if (!is_array($row)) {
                realdbFail('批量造数行形状非法');
            }
            $marks[] = '(' . implode(',', array_fill(0, count($row), '?')) . ')';
            foreach ($row as $value) {
                $params[] = $value;
            }
        }
        $statement = $pdo->prepare($sql . ' VALUES ' . implode(',', $marks));
        $statement->execute($params);
    }
}

function realdbSeed(PDO $pdo, string $driver, int $items, int $events, int $partitions): void
{
    $pdo->exec('DELETE FROM sand_bench_event_outbox');
    $pdo->exec('DELETE FROM sand_bench_write');
    $pdo->exec('DELETE FROM sand_bench_item');
    $itemRows = [];
    $payload = str_repeat('benchmark-', 8);
    for ($id = 1; $id <= $items; $id++) {
        $itemRows[] = [$id, ($id % 12) + 1, 'item-' . $id, $payload . $id];
    }
    realdbExecBatch($pdo, 'INSERT INTO sand_bench_item (id, org_id, code, payload)', $itemRows, 4);
    $baseEvents = min($events, 1000000);
    if ($driver === 'mysql84') {
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $source = 'SELECT d1.d + d2.d * 10 + d3.d * 100 + d4.d * 1000 + d5.d * 10000 + d6.d * 100000 + 1 AS id'
            . ' FROM ' . $digits . ' d1 CROSS JOIN ' . $digits . ' d2 CROSS JOIN ' . $digits . ' d3'
            . ' CROSS JOIN ' . $digits . ' d4 CROSS JOIN ' . $digits . ' d5 CROSS JOIN ' . $digits . ' d6';
        $pdo->exec(
            "INSERT INTO sand_bench_event_outbox (id, org_id, shard_id, event_type, payload, state, consumer)"
            . " SELECT id, (id % 12) + 1, id % " . $partitions . ", 'bench.event', CONCAT('payload-', id), 'pending', '' FROM (" . $source . ") seq"
            . ' WHERE id <= ' . $baseEvents,
        );
    } else {
        $pdo->exec(
            "INSERT INTO sand_bench_event_outbox (id, org_id, shard_id, event_type, payload, state, consumer)"
            . " SELECT id, (id % 12) + 1, id % " . $partitions . ", 'bench.event', 'payload-' || id, 'pending', ''"
            . ' FROM generate_series(1, ' . $baseEvents . ') AS seq(id)',
        );
    }
    $seeded = $baseEvents;
    while ($seeded < $events) {
        $copy = min($seeded, $events - $seeded);
        $pdo->exec(
            'INSERT INTO sand_bench_event_outbox (id, org_id, shard_id, event_type, payload, state, consumer)'
            . " SELECT id + " . $seeded . ", org_id, shard_id, event_type, payload, 'pending', ''"
            . ' FROM sand_bench_event_outbox WHERE id <= ' . $copy,
        );
        $seeded += $copy;
    }
    realdbSeedAuthz($pdo, $driver);
}

function realdbSeedAuthz(PDO $pdo, string $driver): void
{
    $password = password_hash('bench-password-not-used', PASSWORD_ARGON2ID);
    $pdo->exec('DELETE FROM sand_system_session');
    $pdo->exec('DELETE FROM sand_system_user_role');
    $pdo->exec('DELETE FROM sand_system_role_permission');
    $pdo->exec('DELETE FROM sand_system_role');
    $pdo->exec('DELETE FROM sand_system_user');
    $pdo->exec('DELETE FROM sand_system_dept');
    $boolean = static fn(bool $value): int => $value ? 1 : 0;
    $pdo->prepare('INSERT INTO sand_system_dept (id, parent_id, name, sort, status) VALUES (?, NULL, ?, ?, ?)')
        ->execute([910001, '压测根部门', 1, 1]);
    $pdo->prepare(
        'INSERT INTO sand_system_user (id, username, phone, nickname, email, dept_id, password_hash, password_policy_tier, must_change_password, is_super, is_admin, authz_version, status)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    )->execute([910001, 'benchuser', '13900000000', '压测用户', 'bench@example.com', 910001, $password, 'normal', $boolean(false), $boolean(false), $boolean(false), 1, 1]);
    $pdo->prepare('INSERT INTO sand_system_role (id, name, code, data_scope, is_system, is_super, status, authz_version) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([910001, '压测角色', 'bench-role', 'all', $boolean(false), $boolean(false), 1, 1]);
    $pdo->prepare('INSERT INTO sand_system_role_permission (role_id, permission_code) VALUES (?, ?)')->execute([910001, 'bench:item:read']);
    $pdo->prepare('INSERT INTO sand_system_user_role (user_id, role_id) VALUES (?, ?)')->execute([910001, 910001]);
    $expire = gmdate('Y-m-d H:i:s', time() + 86400);
    $tokenHash = hash('sha256', 'real-bench-session-token');
    $pdo->prepare(
        'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, device_label, expire_time) VALUES (?, ?, ?, ?, ?, ?)',
    )->execute([910001, $tokenHash, 'password', '127.0.0.1', 'real-bench', $expire]);
}

function realdbResetOutbox(PDO $pdo): void
{
    $pdo->exec("UPDATE sand_bench_event_outbox SET state = 'pending', consumer = '', consumed_time = NULL");
}

function realdbEnsureJwt(string $serverRoot): ?string
{
    $configFile = $serverRoot . '/config/plugin/tinywan/jwt/app.php';
    $existing = is_file($configFile) ? file_get_contents($configFile) : false;
    if (is_string($existing) && !str_contains($existing, '__JWT_ACCESS_SECRET_KEY__')) {
        return null;
    }
    $template = $serverRoot . '/vendor/tinywan/jwt/src/config/plugin/tinywan/jwt/app.php';
    $content = is_file($template) ? file_get_contents($template) : false;
    if (!is_string($content)) {
        realdbFail('缺少 tinywan/jwt 配置模板');
    }
    $content = strtr($content, [
        '__JWT_ACCESS_SECRET_KEY__' => bin2hex(random_bytes(32)),
        '__JWT_REFRESH_SECRET_KEY__' => bin2hex(random_bytes(32)),
    ]);
    if (!is_dir(dirname($configFile)) && !mkdir(dirname($configFile), 0775, true) && !is_dir(dirname($configFile))) {
        realdbFail('无法创建 JWT 配置目录');
    }
    file_put_contents($configFile, $content, LOCK_EX);
    chmod($configFile, 0600);

    return $configFile;
}

function realdbLinkFixture(string $root): callable
{
    $link = $root . '/server/config/plugin/sandrealbench';
    $target = '../../../benchmarks/fixture/plugin';
    if (file_exists($link) || is_link($link)) {
        if (is_link($link) && readlink($link) === $target) {
            unlink($link);
        } else {
            realdbFail($link . ' 已存在且不是本套件链接');
        }
    }
    if (!symlink($target, $link)) {
        realdbFail('无法创建真实库压测插件链接');
    }

    return static function () use ($link, $target): void {
        if (is_link($link) && readlink($link) === $target) {
            unlink($link);
        }
    };
}

function realdbWaitHttp(string $url, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $context);
        if (is_string($body) && str_contains($body, '"status":"ok"')) {
            return;
        }
        usleep(200000);
    }
    realdbFail('服务未在 ' . $seconds . ' 秒内就绪：' . $url);
}

function realdbServerRunning(string $root): bool
{
    $pidFile = $root . '/server/runtime/webman.pid';
    if (!is_file($pidFile)) {
        return false;
    }
    $pid = (int) trim((string) file_get_contents($pidFile));
    if ($pid <= 0 || !is_dir('/proc/' . $pid)) {
        return false;
    }
    $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');

    return is_string($cmdline) && (str_contains($cmdline, 'start.php') || str_contains($cmdline, 'WorkerMan'));
}

/** @param array<string, string> $env */
function realdbStartServer(string $root, array $env, string $logFile): void
{
    if (PHP_OS_FAMILY !== 'Linux') {
        realdbFail('真实库压测依赖 Linux /proc 采集 worker、内存和连接证据，当前系统请改用 Linux 容器运行');
    }
    if (is_file($root . '/server/.env')) {
        realdbFail('检测到 server/.env；它会覆盖压测注入的数据库和 Redis 配置，请使用干净检出运行');
    }
    if (realdbServerRunning($root)) {
        realdbFail('检测到本检出的 Workerman 已在运行；为避免误停现有服务，压测已拒绝启动');
    }
    $port = (int) ($env['SANDADMIN_SERVER_PORT'] ?? 0);
    if ($port > 0 && realdbWorkerPids($port) !== []) {
        realdbFail('端口 ' . $port . ' 已有 webman worker，压测已拒绝启动');
    }
    $code = realdbCommand(['php', 'start.php', 'start', '-d'], $root . '/server', $env, $logFile);
    if ($code !== 0) {
        realdbStopOwnedServer($root, $env, $logFile);
        realdbFail('Workerman 启动失败，详情见 ' . $logFile);
    }
    if ($port > 0) {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            if (realdbWorkerPids($port) !== []) {
                return;
            }
            usleep(100000);
        }
        realdbStopOwnedServer($root, $env, $logFile);
        realdbFail('Workerman 未启动本端口 worker；可能已有实例占用共享 PID 文件，详情见 ' . $logFile);
    }
}

/** @param array<string, string> $env */
function realdbStopOwnedServer(string $root, array $env, string $logFile): void
{
    if (!realdbServerRunning($root)) {
        return;
    }
    realdbCommand(['php', 'start.php', 'stop'], $root . '/server', $env, $logFile);
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline && realdbServerRunning($root)) {
        usleep(100000);
    }
}

/** @param array<string, string> $env */
function realdbStopServer(string $root, array $env, string $logFile): void
{
    realdbCommand(['php', 'start.php', 'stop'], $root . '/server', $env, $logFile);
}

function realdbWaitPortFree(int $port, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $result = realdbShell('lsof -nP -iTCP:' . $port . ' -sTCP:LISTEN 2>/dev/null');
        if (trim($result['stdout']) === '') {
            return;
        }
        usleep(200000);
    }
    realdbFail('端口 ' . $port . ' 未释放');
}

/** @return list<int> */
function realdbWorkerPids(int $port): array
{
    $pids = [];
    $dirs = glob('/proc/[0-9]*', GLOB_ONLYDIR);
    if (!is_array($dirs)) {
        return $pids;
    }
    foreach ($dirs as $dir) {
        $cmdline = @file_get_contents($dir . '/cmdline');
        if (is_string($cmdline) && preg_match('/^WorkerMan: worker process\s+webman\s+http:\/\/127\.0\.0\.1:' . $port . '\b/', $cmdline) === 1) {
            $pids[] = (int) basename($dir);
        }
    }

    return $pids;
}

/** @return array<string, mixed> */
function realdbWorkerSnapshot(int $port): array
{
    $pids = realdbWorkerPids($port);
    $rows = [];
    $total = 0.0;
    $max = 0.0;
    foreach ($pids as $pid) {
        $rssKb = 0;
        $stat = @file_get_contents('/proc/' . $pid . '/status');
        if (is_string($stat) && preg_match('/VmRSS:\s+(\d+)\s+kB/', $stat, $match) === 1) {
            $rssKb = (int) $match[1];
        }
        $mb = round($rssKb / 1024, 2);
        $rows[] = ['pid' => $pid, 'rss_mb' => $mb];
        $total += $mb;
        $max = max($max, $mb);
    }

    return ['count' => count($pids), 'total_rss_mb' => round($total, 2), 'max_rss_mb' => round($max, 2), 'workers' => $rows];
}

function realdbStartSampler(int $port, int $dbPort, int $redisPort, string $csvFile, string $sentinelFile): int
{
    file_put_contents($sentinelFile, "1\n");
    $script = realdbRoot() . '/tools/perf/sampler.php';
    $command = 'php ' . escapeshellarg($script)
        . ' --port=' . $port . ' --db-port=' . $dbPort . ' --redis-port=' . $redisPort
        . ' --out=' . escapeshellarg($csvFile) . ' --sentinel=' . escapeshellarg($sentinelFile)
        . ' >/dev/null 2>&1 & echo $!';
    $result = realdbShell($command);
    $pid = (int) trim($result['stdout']);
    if ($pid <= 0) {
        realdbFail('采样器启动失败');
    }

    return $pid;
}

function realdbStopSampler(int $pid, string $sentinelFile): void
{
    if (is_file($sentinelFile)) {
        unlink($sentinelFile);
    }
    if ($pid > 0) {
        realdbShell('kill ' . $pid . ' >/dev/null 2>&1');
    }
}

function realdbLuaString(string $value): string
{
    return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n']) . '"';
}

/** @return array<string, array<string, mixed>> */
function realdbScenarios(int $items): array
{
    return [
        'readonly_query' => [
            'method' => 'GET',
            'path' => '/api/dev/real-bench/cache-read?item_id=1',
            'expect_status' => 200,
            'lua' => "math.randomseed(os.time())\nfunction request()\n  return wrk.format(\"GET\", \"/api/dev/real-bench/cache-read?item_id=\" .. math.random(1, " . $items . "))\nend\n",
        ],
        'authz_check' => [
            'method' => 'GET',
            'path' => '/api/dev/real-bench/authz',
            'headers' => ['Cookie' => 'sandadmin_session=real-bench-session-token'],
            'expect_status' => 200,
            'lua' => '',
        ],
        'snowflake_batch_write' => [
            'method' => 'POST',
            'path' => '/api/dev/real-bench/id-batch',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{}',
            'expect_status' => 200,
            'lua' => '',
        ],
        'org_page_list' => [
            'method' => 'GET',
            'path' => '/api/dev/real-bench/org-items?org_id=1&page=1&page_size=20',
            'expect_status' => 200,
            'lua' => "math.randomseed(os.time())\nfunction request()\n  local org_id = math.random(1, 12)\n  local page = math.random(1, 10)\n  return wrk.format(\"GET\", \"/api/dev/real-bench/org-items?org_id=\" .. org_id .. \"&page=\" .. page .. \"&page_size=20\")\nend\n",
        ],
        'outbox_consume' => [
            'method' => 'POST',
            'path' => '/api/dev/real-bench/outbox-consume?batch_size=10',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{}',
            'expect_status' => 200,
            'lua' => '',
        ],
    ];
}

/** @param array<string, mixed> $scenario */
function realdbWriteWrkScript(string $outDir, string $name, array $scenario, bool $statusMode = false): string
{
    $template = realdbRoot() . '/benchmarks/wrk/report.lua';
    $base = file_get_contents($template);
    if (!is_string($base)) {
        realdbFail('缺少 wrk 报告模板');
    }
    $prefix = '';
    foreach (($scenario['headers'] ?? []) as $header => $value) {
        $prefix .= 'wrk.headers[' . realdbLuaString((string) $header) . '] = ' . realdbLuaString((string) $value) . "\n";
    }
    if (($scenario['method'] ?? 'GET') !== 'GET' || ($scenario['body'] ?? null) !== null) {
        $prefix .= 'wrk.method = ' . realdbLuaString((string) $scenario['method']) . "\n";
        $prefix .= 'wrk.body = ' . realdbLuaString((string) ($scenario['body'] ?? '')) . "\n";
    }
    $prefix .= (string) ($scenario['lua'] ?? '');
    $file = $outDir . '/wrk-' . $name . ($statusMode ? '-status' : '') . '.lua';
    file_put_contents($file, $prefix . $base);

    return $file;
}

/** @param array<string, mixed> $scenario @param array<string, string> $env @return array<string, mixed> */
function realdbRunWrk(string $outDir, string $name, array $scenario, string $baseUrl, string $root, array $env, int $threads, int $connections, int $duration): array
{
    $script = realdbWriteWrkScript($outDir, $name, $scenario);
    $rawFile = $outDir . '/' . $name . '.txt';
    $command = ['wrk', '-t' . $threads, '-c' . $connections, '-d' . $duration . 's', '--latency', '-s', $script, $baseUrl . $scenario['path']];
    $code = realdbCommand($command, $root . '/server', $env, $rawFile);
    if ($code !== 0) {
        realdbFail($name . ' wrk 执行失败');
    }
    $parsed = realdbParseWrkJson($rawFile);
    $parsed['file'] = basename($rawFile);

    return $parsed;
}

/** @return array<string, mixed> */
function realdbParseWrkJson(string $file): array
{
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        realdbFail('无法读取 wrk 输出 ' . $file);
    }
    foreach (array_reverse($lines) as $line) {
        if (str_starts_with(trim($line), '{')) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
    }
    realdbFail('wrk 输出缺少 JSON：' . $file);
}

/** @param list<array<string, mixed>> $runs @return array<string, mixed> */
function realdbSummarize(array $runs): array
{
    $rates = [];
    $p50 = [];
    $p95 = [];
    $p99 = [];
    $p999 = [];
    $errors = 0;
    $statusErrors = 0;
    $requests = 0;
    $eventRates = [];
    $consumedEvents = 0;
    foreach ($runs as $run) {
        $seconds = max(1, (int) $run['duration_us']) / 1000000;
        $rates[] = ((int) $run['requests']) / $seconds;
        if (isset($run['consumed_events'])) {
            $eventRates[] = ((int) $run['consumed_events']) / $seconds;
            $consumedEvents += (int) $run['consumed_events'];
        }
        $p50[] = (float) $run['latency_p50_us'];
        $p95[] = (float) $run['latency_p95_us'];
        $p99[] = (float) $run['latency_p99_us'];
        $p999[] = (float) $run['latency_p999_us'];
        $errors += (int) $run['connect_errors'] + (int) $run['read_errors'] + (int) $run['write_errors'] + (int) $run['timeout_errors'];
        $statusErrors += (int) ($run['status_errors'] ?? 0);
        $requests += (int) $run['requests'];
    }
    sort($rates);
    sort($p50);
    sort($p95);
    sort($p99);
    sort($p999);
    sort($eventRates);
    $middle = static function (array $values): float {
        return (float) $values[intdiv(count($values) - 1, 2)];
    };

    return [
        'qps_median' => round($middle($rates), 2),
        'qps_min' => round(min($rates), 2),
        'qps_max' => round(max($rates), 2),
        'p50_us_median' => round($middle($p50), 0),
        'p95_us_median' => round($middle($p95), 0),
        'p99_us_median' => round($middle($p99), 0),
        'p999_us_median' => round($middle($p999), 0),
        'transport_errors' => $errors,
        'status_errors' => $statusErrors,
        'error_rate' => $requests > 0 ? round(($errors + $statusErrors) / $requests, 6) : null,
        'transport_errors_per_100k' => $requests > 0 ? round($errors / $requests * 100000, 2) : null,
        'requests' => $requests,
        'events_per_second_median' => $eventRates === [] ? null : round($middle($eventRates), 2),
        'consumed_events' => $consumedEvents,
        'outbox_saturated' => array_reduce($runs, static fn(bool $carry, array $run): bool => $carry || (($run['outbox_saturated'] ?? false) === true), false),
        'runs' => $runs,
    ];
}

/** @return array<string, int> */
function realdbGateThresholds(): array
{
    return [
        'readonly_query_qps' => 5000,
        'authz_check_qps' => 1000,
        'snowflake_batch_write_qps' => 500,
        'org_page_list_qps' => 800,
        'outbox_consume_qps' => 300,
        'outbox_consume_events_per_second' => 3000,
        'readonly_query_p95_ms' => 50,
        'authz_check_p95_ms' => 80,
        'snowflake_batch_write_p95_ms' => 100,
        'org_page_list_p95_ms' => 300,
        'outbox_consume_p95_ms' => 150,
    ];
}

/** @return array<string, float|int> */
function realdbSummarizeSampler(string $file): array
{
    $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    if (!is_array($lines) || count($lines) < 2) {
        return ['samples' => 0];
    }
    array_shift($lines);
    $cpuValues = [];
    $rssValues = [];
    $dbValues = [];
    $redisValues = [];
    foreach ($lines as $line) {
        $row = str_getcsv((string) $line);
        $rssValues[] = (float) ($row[2] ?? 0);
        $cpuValues[] = (float) ($row[4] ?? 0);
        $dbValues[] = (float) ($row[5] ?? 0);
        $redisValues[] = (float) ($row[6] ?? 0);
    }
    $average = static function (array $values): float {
        return $values === [] ? 0.0 : array_sum($values) / count($values);
    };

    return [
        'samples' => count($lines),
        'cpu_percent_avg' => round($average($cpuValues), 2),
        'cpu_percent_max' => round(max($cpuValues), 2),
        'total_rss_mb_max' => round(max($rssValues), 2),
        'db_connections_avg' => round($average($dbValues), 2),
        'db_connections_max' => round(max($dbValues), 2),
        'redis_connections_avg' => round($average($redisValues), 2),
        'redis_connections_max' => round(max($redisValues), 2),
    ];
}

/** @param array<string, mixed> $scenarios @return array<string, mixed> */
function realdbEvaluate(array $scenarios): array
{
    $thresholds = realdbGateThresholds();
    $failures = [];
    $required = ['readonly_query', 'authz_check', 'snowflake_batch_write', 'org_page_list', 'outbox_consume'];
    foreach ($required as $name) {
        if (!isset($scenarios[$name]) || !is_array($scenarios[$name])) {
            $failures[] = $name . ' 结果缺失';
        }
    }
    foreach ($scenarios as $name => $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach (['qps_median', 'p95_us_median', 'requests'] as $key) {
            if (!is_numeric($row[$key] ?? null)) {
                $failures[] = $name . ' 缺少 ' . $key;
            }
        }
        if ((int) ($row['requests'] ?? 0) <= 0) {
            $failures[] = $name . ' 请求数为空';
        }
        $strict = is_array($row['strict_validation'] ?? null) ? $row['strict_validation'] : [];
        foreach (['requests', 'client_errors', 'status_5xx', 'error_rate'] as $key) {
            if (!is_numeric($strict[$key] ?? null)) {
                $failures[] = $name . ' 严格计数缺少 ' . $key;
            }
        }
        if ((int) ($strict['requests'] ?? 0) <= 0) {
            $failures[] = $name . ' 严格计数请求数为空';
        }
        $qps = (float) ($row['qps_median'] ?? 0);
        $p95ms = ((float) ($row['p95_us_median'] ?? 999999999)) / 1000;
        if ($qps < (float) ($thresholds[$name . '_qps'] ?? 0)) {
            $failures[] = $name . ' QPS ' . $qps . ' 低于红线 ' . $thresholds[$name . '_qps'];
        }
        if ($p95ms > (float) ($thresholds[$name . '_p95_ms'] ?? 0)) {
            $failures[] = $name . ' P95 ' . $p95ms . 'ms 高于红线 ' . $thresholds[$name . '_p95_ms'] . 'ms';
        }
        if (isset($thresholds[$name . '_events_per_second'])) {
            $eventRate = (float) ($row['events_per_second_median'] ?? 0);
            if (!is_numeric($row['events_per_second_median'] ?? null)) {
                $failures[] = $name . ' 缺少事件吞吐';
            }
            if ((int) ($row['consumed_events'] ?? 0) <= 0) {
                $failures[] = $name . ' 消耗事件数为空';
            }
            if ($eventRate < (float) $thresholds[$name . '_events_per_second']) {
                $failures[] = $name . ' 事件吞吐 ' . $eventRate . '/秒 低于红线 ' . $thresholds[$name . '_events_per_second'] . '/秒';
            }
        }
        $strictRate = array_key_exists('error_rate', $strict) ? (float) $strict['error_rate'] : 1.0;
        if ($strictRate > 0.001) {
            $failures[] = $name . ' 严格计数总错误率超过 0.1%';
        }
        if (($row['outbox_saturated'] ?? false) === true) {
            $failures[] = $name . ' 出箱事件消耗超过造数 80%，需加大 events 重跑';
        }
    }

    return ['pass' => $failures === [], 'failures' => $failures, 'thresholds' => $thresholds];
}

/** @param array<string, mixed> $scenarios @param array<string, mixed> $gate @param array<string, float|int> $samplerSummary */
function realdbRenderReport(array $scenarios, array $gate, string $driver, array $environment, array $memoryBefore, array $memoryAfter, array $samplerSummary): string
{
    $lines = [
        '# SandAdmin 真实库压测报告（' . $driver . '）',
        '',
        '本报告由 `tools/perf/real-db-run.php` 从当轮 wrk JSON 机械生成，不做估算。',
        '',
        '- 时间（UTC）：' . gmdate('c'),
        '- PHP：' . PHP_VERSION,
        '- driver：' . $driver,
        '- workers：' . (string) ($environment['workers'] ?? '未知'),
        '- 门禁：' . (($gate['pass'] ?? false) === true ? 'PASS' : 'FAIL'),
        '- worker RSS：压测前合计 ' . (string) ($memoryBefore['total_rss_mb'] ?? 0) . ' MiB，压测后合计 ' . (string) ($memoryAfter['total_rss_mb'] ?? 0) . ' MiB',
        '- CPU：web worker 合计平均 ' . (string) ($samplerSummary['cpu_percent_avg'] ?? 0) . '%，峰值 ' . (string) ($samplerSummary['cpu_percent_max'] ?? 0) . '%',
        '- 数据库连接：平均 ' . (string) ($samplerSummary['db_connections_avg'] ?? 0) . '，峰值 ' . (string) ($samplerSummary['db_connections_max'] ?? 0) . '；Redis 连接峰值 ' . (string) ($samplerSummary['redis_connections_max'] ?? 0),
        '',
        '| 场景 | QPS 中位 | 事件/秒中位 | P50 ms | P95 ms | P99 ms | P99.9 ms | 请求数 | wrk传输错误/10万 | 严格错误率 |',
        '| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |',
    ];
    foreach ($scenarios as $name => $row) {
        if (!is_array($row)) {
            continue;
        }
        $eventsRate = $row['events_per_second_median'] ?? '—';
        $lines[] = '| ' . $name . ' | ' . $row['qps_median'] . ' | ' . $eventsRate . ' | ' . round(((float) $row['p50_us_median']) / 1000, 2)
            . ' | ' . round(((float) $row['p95_us_median']) / 1000, 2)
            . ' | ' . round(((float) $row['p99_us_median']) / 1000, 2)
            . ' | ' . round(((float) $row['p999_us_median']) / 1000, 2)
            . ' | ' . $row['requests'] . ' | ' . $row['transport_errors_per_100k'] . ' | ' . ($row['strict_validation']['error_rate'] ?? '未测') . ' |';
    }
    $lines[] = '';
    $lines[] = '## 门禁失败项';
    $lines[] = '';
    if (($gate['failures'] ?? []) === []) {
        $lines[] = '无。';
    } else {
        foreach ((array) $gate['failures'] as $failure) {
            $lines[] = '- ' . $failure;
        }
    }
    $lines[] = '';
    $lines[] = '资源曲线见同目录 `sampler.csv`；数据库连接占用按 web worker 到数据库端口的 TCP 连接数采样。';

    return implode("\n", $lines) . "\n";
}
