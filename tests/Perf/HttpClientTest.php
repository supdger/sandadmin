<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\HttpClient;

final class HttpClientTest extends TestCase
{
    public function testInheritedProxyEnvironmentDoesNotInterceptLoopbackRequest(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($probe, '无法选择测试端口：' . $error);
        $socketName = stream_socket_get_name($probe, false);
        fclose($probe);
        self::assertIsString($socketName);
        $port = (int) substr($socketName, (int) strrpos($socketName, ':') + 1);
        $log = sys_get_temp_dir() . '/sand-perf-http-client-' . bin2hex(random_bytes(4)) . '.log';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, perfRepoRoot() . '/tools/perf/fixture/selftest-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        self::assertIsResource($process);
        $names = ['HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'http_proxy', 'https_proxy', 'all_proxy'];
        $previous = [];
        foreach ($names as $proxyName) {
            $value = getenv($proxyName);
            $previous[$proxyName] = is_string($value) ? $value : null;
            putenv($proxyName . '=http://127.0.0.1:1');
        }
        try {
            $ready = false;
            for ($index = 0; $index < 30; $index++) {
                $response = HttpClient::request('GET', 'http://127.0.0.1:' . $port . '/health/live', [], null, 0.3);
                if ($response['status'] === 200) {
                    $ready = true;
                    break;
                }
                usleep(50000);
            }
            self::assertTrue($ready, '代理环境变量不应拦截直连 loopback 请求');
        } finally {
            foreach ($previous as $proxyName => $value) {
                if ($value === null) {
                    putenv($proxyName);
                } else {
                    putenv($proxyName . '=' . $value);
                }
            }
            proc_terminate($process);
            proc_close($process);
            @unlink($log);
        }
    }
}
