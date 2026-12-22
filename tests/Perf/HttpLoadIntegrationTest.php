<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\HttpClient;
use SandadminPerf\IsolationGuard;
use SandadminPerf\WorkerProcess;

final class HttpLoadIntegrationTest extends TestCase
{
    public function testPlanUrlsOutsideIsolationTargetAreRejectedBeforeAnyProbe(): void
    {
        self::assertSame(
            'http://127.0.0.1:8791/health/live',
            IsolationGuard::requestUrl('http://127.0.0.1:8791', 'http://127.0.0.1:8791/health/live'),
        );
        foreach ([
            'http://192.0.2.10:8791/health/live',
            '//192.0.2.10:8791/health/live',
            'http://127.0.0.1:8999/health/live',
            'http://127.0.0.1:8791@192.0.2.10:8791/health/live',
            'health/live',
        ] as $path) {
            $plan = sys_get_temp_dir() . '/sand-perf-url-plan-' . bin2hex(random_bytes(3)) . '.json';
            file_put_contents($plan, json_encode(['base_url' => 'http://127.0.0.1:8791', 'requests' => [['path' => $path]]], JSON_UNESCAPED_SLASHES));
            try {
                $run = perfRunCommand([PHP_BINARY, perfRepoRoot() . '/tools/perf/http-load.php', '--plan=' . $plan, '--duration=1']);
                self::assertSame(2, $run['code'], $path . ' 输出：' . $run['output']);
                self::assertStringContainsString('越界', $run['output']);
            } finally {
                @unlink($plan);
            }
        }
    }

    public function testHttpLoadDriverRunsAgainstFixtureServer(): void
    {
        $root = perfRepoRoot();
        $port = 8791;
        $socket = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
        self::assertIsResource($socket, '8791 隔离测试端口被占用：' . $error);
        fclose($socket);

        $serverLog = sys_get_temp_dir() . '/sand-perf-fixture-' . $port . '.log';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/tools/perf/fixture/selftest-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
            $pipes,
        );
        self::assertIsResource($process);
        $fixtureBase = sys_get_temp_dir() . '/sand-perf-http-load-fixture-' . bin2hex(random_bytes(4));
        $fixtureServerRoot = $fixtureBase . '/server';
        mkdir($fixtureServerRoot, 0775, true);
        file_put_contents($fixtureServerRoot . '/.sand-perf-isolation', "ci-test\n");
        file_put_contents($fixtureServerRoot . '/.env', "DB_HOST=127.0.0.1\nDB_PORT=5432\nDB_NAME=sand_test\n");
        file_put_contents($fixtureServerRoot . '/start.php', <<<'PHP'
<?php
$child = pcntl_fork();
if ($child === 0) {
    cli_set_process_title('WorkerMan: worker process  webman http://127.0.0.1:8791');
    while (true) { sleep(1); }
}
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use ($child): void {
        if ($child > 0 && function_exists('posix_kill')) { @posix_kill($child, SIGTERM); }
        exit(0);
    });
}
while (true) { sleep(1); }
PHP);
        $master = proc_open(
            [PHP_BINARY, 'start.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $fixtureBase . '/master.log', 'a'], 2 => ['file', $fixtureBase . '/master.log', 'a']],
            $masterPipes,
            $fixtureServerRoot,
        );
        self::assertIsResource($master);
        $planFile = sys_get_temp_dir() . '/sand-perf-plan-' . $port . '.json';
        $resultFile = sys_get_temp_dir() . '/sand-perf-result-' . $port . '.json';
        $redirectResultFile = sys_get_temp_dir() . '/sand-perf-redirect-result-' . $port . '.json';
        try {
            $ready = false;
            for ($index = 0; $index < 30; $index++) {
                $response = HttpClient::request('GET', 'http://127.0.0.1:' . $port . '/health/live', [], null, 0.4);
                if (HttpClient::healthOk($response, 200, 'ok')) {
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            self::assertTrue($ready, 'fixture server 未就绪');
            $workers = [];
            for ($index = 0; $index < 20; $index++) {
                $workers = WorkerProcess::snapshot($port, '127.0.0.1');
                if ($workers !== []) {
                    break;
                }
                usleep(100000);
            }
            self::assertNotSame([], $workers, 'fixture Webman worker 未就绪');

            file_put_contents($planFile, json_encode([
                'base_url' => 'http://127.0.0.1:' . $port,
                'requests' => [
                    ['name' => 'health_live', 'method' => 'GET', 'path' => '/health/live', 'expected_status' => 200, 'expect' => 'health'],
                    ['name' => 'health_ready', 'method' => 'GET', 'path' => '/health/ready', 'expected_status' => 200, 'expect' => 'health'],
                    ['name' => 'auth_me', 'method' => 'GET', 'path' => '/api/admin/v1/auth/me', 'expected_status' => 200, 'expect' => 'envelope'],
                ],
            ], JSON_UNESCAPED_SLASHES));
            $run = perfRunCommand([
                PHP_BINARY,
                $root . '/tools/perf/http-load.php',
                '--plan=' . $planFile,
                '--concurrency=2',
                '--duration=1',
                '--output=' . $resultFile,
                '--server-root=' . $fixtureServerRoot,
                '--isolation-token=ci-test',
            ]);
            self::assertSame(0, $run['code'], $run['output']);
            self::assertFileExists($resultFile);
            $result = json_decode((string) file_get_contents($resultFile), true);
            self::assertIsArray($result);
            self::assertGreaterThan(0, $result['requests']);
            self::assertSame(0, $result['errors']);
            self::assertEquals(0.0, $result['error_rate']);
            self::assertArrayHasKey('health_live', $result['operations']);
            self::assertArrayHasKey('auth_me', $result['operations']);
            self::assertArrayHasKey('health_ready', $result['operations']);

            file_put_contents($planFile, json_encode([
                'base_url' => 'http://127.0.0.1:' . $port,
                'requests' => [
                    ['name' => 'redirect_out', 'method' => 'GET', 'path' => '/redirect-out', 'expected_status' => 302, 'expect' => 'status'],
                ],
            ], JSON_UNESCAPED_SLASHES));
            $redirectRun = perfRunCommand([
                PHP_BINARY,
                $root . '/tools/perf/http-load.php',
                '--plan=' . $planFile,
                '--concurrency=1',
                '--duration=1',
                '--output=' . $redirectResultFile,
                '--server-root=' . $fixtureServerRoot,
                '--isolation-token=ci-test',
            ]);
            self::assertSame(1, $redirectRun['code'], $redirectRun['output']);
            $redirectResult = json_decode((string) file_get_contents($redirectResultFile), true);
            self::assertIsArray($redirectResult);
            self::assertGreaterThan(0, $redirectResult['errors']);
            self::assertGreaterThan(0, $redirectResult['operations']['redirect_out']['errors']);
        } finally {
            proc_terminate($process);
            proc_close($process);
            proc_terminate($master);
            proc_close($master);
            usleep(100000);
            $ps = (string) shell_exec('ps -axo pid=,args= 2>/dev/null');
            foreach (explode("\n", $ps) as $line) {
                if (str_contains($line, 'WorkerMan: worker process  webman http://127.0.0.1:8791')) {
                    $pid = (int) trim($line);
                    if ($pid > 0 && function_exists('posix_kill')) {
                        @posix_kill($pid, SIGTERM);
                    }
                }
            }
            perfRemoveTree($fixtureBase);
            @unlink($planFile);
            @unlink($resultFile);
            @unlink($redirectResultFile);
            @unlink($serverLog);
        }
    }
}
