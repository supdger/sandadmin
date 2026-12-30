<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once dirname(__DIR__, 2) . '/server/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/HttpClient.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/PerfMath.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/SampleStats.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/LoadRunner.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/ReportGenerator.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/WorkerProcess.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/Redactor.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/WhitelistCommand.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/RecoveryRegistry.php';
require_once dirname(__DIR__, 2) . '/tools/perf/lib/IsolationGuard.php';

/** @param list<string> $command @param array<string,string> $env @return array{code:int,output:string} */
function perfRunCommand(array $command, array $env = []): array
{
    $assignments = '';
    foreach ($env as $name => $value) {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new InvalidArgumentException('测试环境变量名非法');
        }
        $assignments .= $name . '=' . escapeshellarg($value) . ' ';
    }
    $line = ($assignments !== '' ? 'env ' . $assignments : '') . implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1';
    $output = [];
    $code = 1;
    exec($line, $output, $code);

    return ['code' => $code, 'output' => implode("\n", $output)];
}

function perfRemoveTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        if ($item instanceof SplFileInfo) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function perfRepoRoot(): string
{
    return dirname(__DIR__, 2);
}

/** 生成与真实 Webman 同拓扑的自测夹具 start.php：master fork 出 worker，由 worker 真正监听 127.0.0.1:8791 并响应 HTTP。 */
function perfFixtureStartPhp(int $port = 8791): string
{
    $code = <<<'PHP'
<?php
$port = __PORT__;
$child = pcntl_fork();
if ($child === 0) {
    cli_set_process_title('WorkerMan: worker process  webman http://127.0.0.1:' . $port);
    $running = true;
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () use (&$running): void { $running = false; });
    }
    $server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
    if (!is_resource($server)) {
        fwrite(STDERR, "fixture bind failed: {$errstr}\n");
        exit(1);
    }
    while ($running) {
        $conn = @stream_socket_accept($server, 0.2);
        if (!is_resource($conn)) {
            continue;
        }
        stream_set_timeout($conn, 1);
        $raw = '';
        while (!str_contains($raw, "\r\n\r\n") && strlen($raw) < 16384) {
            $chunk = fread($conn, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $raw .= $chunk;
        }
        $firstLine = strtok($raw, "\r\n");
        $parts = is_string($firstLine) ? explode(' ', $firstLine) : [];
        $uri = $parts[1] ?? '/';
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $status = 200;
        $reason = 'OK';
        $extraHeaders = '';
        if ($path === '/health/live') {
            $body = (string) json_encode(['status' => 'ok', 'message' => 'live'], JSON_UNESCAPED_SLASHES);
        } elseif ($path === '/health/ready') {
            $stateFile = getenv('SAND_PERF_FIXTURE_READY_FILE');
            $state = is_string($stateFile) && is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : 'ready';
            if ($state === 'not_ready') {
                $status = 503;
                $reason = 'Service Unavailable';
                $body = (string) json_encode(['status' => 'not_ready', 'message' => 'not ready', 'checks' => []], JSON_UNESCAPED_SLASHES);
            } else {
                $body = (string) json_encode(['status' => 'ready', 'message' => 'ready', 'checks' => []], JSON_UNESCAPED_SLASHES);
            }
        } elseif ($path === '/redirect-out') {
            $status = 302;
            $reason = 'Found';
            $extraHeaders = "Location: http://192.0.2.10:8791/outside\r\n";
            $body = (string) json_encode(['error' => 'redirect'], JSON_UNESCAPED_SLASHES);
        } elseif (str_starts_with($path, '/api/admin/v1/')) {
            $body = (string) json_encode(['code' => 'OK', 'message' => '操作成功', 'data' => ['fixture' => true, 'path' => $path], 'request_id' => 'perf-fixture'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $status = 404;
            $reason = 'Not Found';
            $body = (string) json_encode(['error' => 'not_found'], JSON_UNESCAPED_SLASHES);
        }
        $response = "HTTP/1.1 {$status} {$reason}\r\n"
            . "Content-Type: application/json; charset=utf-8\r\n"
            . $extraHeaders
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n\r\n"
            . $body;
        @fwrite($conn, $response);
        @fclose($conn);
    }
    @fclose($server);
    exit(0);
}
cli_set_process_title('WorkerMan: master process  start_file=' . realpath(__FILE__));
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use ($child): void {
        if ($child > 0 && function_exists('posix_kill')) { @posix_kill($child, SIGTERM); }
        exit(0);
    });
}
while (true) { sleep(1); }
PHP;

    return str_replace('__PORT__', (string) $port, $code);
}
