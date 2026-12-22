<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\HttpClient;

final class HttpLoadIntegrationTest extends TestCase
{
    public function testHttpLoadDriverRunsAgainstFixtureServer(): void
    {
        $root = perfRepoRoot();
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(1024, $port);

        $serverLog = sys_get_temp_dir() . '/sand-perf-fixture-' . $port . '.log';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/tools/perf/fixture/selftest-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
            $pipes,
        );
        self::assertIsResource($process);
        $planFile = sys_get_temp_dir() . '/sand-perf-plan-' . $port . '.json';
        $resultFile = sys_get_temp_dir() . '/sand-perf-result-' . $port . '.json';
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
        } finally {
            proc_terminate($process);
            proc_close($process);
            @unlink($planFile);
            @unlink($resultFile);
            @unlink($serverLog);
        }
    }
}
