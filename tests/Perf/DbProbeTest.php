<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\DbProbe;

final class DbProbeTest extends TestCase
{
    public function testMysqlProcessListOnlySelectsExactWorkerClientPorts(): void
    {
        self::assertSame([11], DbProbe::mysqlWorkerProcessIds([
            ['id' => 11, 'HOST' => '127.0.0.1:51001'],
            ['id' => 12, 'HOST' => '127.0.0.1:51002'],
            ['id' => 13, 'HOST' => '192.0.2.10:51001'],
            ['id' => 14, 'HOST' => 'localhost'],
        ], ['127.0.0.1|51001']));
    }

    public function testMysqlLocalhostProcessListMatchesUniqueNumericLoopbackClients(): void
    {
        self::assertSame([11, 12], DbProbe::mysqlWorkerProcessIds([
            ['id' => 11, 'HOST' => 'localhost:51001'],
            ['id' => 12, 'HOST' => 'localhost:51002'],
            ['id' => 13, 'HOST' => 'localhost:51003'],
        ], ['127.0.0.1|51001', '::1|51002']));
    }

    public function testMysqlAmbiguousLocalhostPortNeverSelectsUnrelatedClients(): void
    {
        self::assertSame([], DbProbe::mysqlWorkerProcessIds([
            ['id' => 11, 'HOST' => 'localhost:51001'],
            ['id' => 12, 'HOST' => 'localhost:51001'],
        ], ['127.0.0.1|51001']));
        self::assertSame([], DbProbe::mysqlWorkerProcessIds([
            ['id' => 13, 'HOST' => 'localhost:51002'],
        ], ['127.0.0.1|51002', '::1|51002']));
    }

    public function testWorkerClientPortsAreBoundToExactProcessAndRemotePort(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, '无法创建 TCP 夹具：' . $error);
        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        $serverPort = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::assertGreaterThan(0, $serverPort);

        $script = sys_get_temp_dir() . '/sand-perf-db-marker-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($script, sprintf(<<<'PHP'
<?php
$socket = stream_socket_client('tcp://127.0.0.1:%d', $errno, $error, 2.0);
if (!is_resource($socket)) {
    exit(2);
}
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
usleep(5000000);
PHP, $serverPort));
        $process = proc_open(
            [PHP_BINARY, $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            self::assertSame("ready\n", fgets($pipes[1]));
            $status = proc_get_status($process);
            $pid = (int) $status['pid'];
            self::assertGreaterThan(0, $pid);

            $ports = DbProbe::workerClientPorts([$pid], $serverPort, '127.0.0.1');
            self::assertNotSame([], $ports, '没有反查到子进程持有的 TCP 客户端端口');
            $endpoints = DbProbe::workerClientEndpoints([$pid], $serverPort, '127.0.0.1');
            self::assertNotSame([], $endpoints);
            self::assertSame('127.0.0.1', $endpoints[0]['host']);
            self::assertSame([], DbProbe::workerClientPorts([$pid], $serverPort + 1, '127.0.0.1'), '远端端口不同时必须过滤掉');
            self::assertSame([], DbProbe::workerClientPorts([$pid], $serverPort, '127.0.0.2'), '远端地址不同时必须过滤掉');
            self::assertSame([], DbProbe::workerClientPorts([getmypid()], $serverPort, '127.0.0.1'), '其他进程不得继承该连接标记');
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($process);
            proc_close($process);
            fclose($server);
            @unlink($script);
        }
    }
}
