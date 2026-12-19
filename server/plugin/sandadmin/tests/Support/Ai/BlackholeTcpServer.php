<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

/** 只接受连接、永不应答的本地 TCP 服务；用于验证 TLS 握手不会卡住事件循环。 */
final class BlackholeTcpServer
{
    /** @var resource|null */
    private $process = null;

    private function __construct(
        public readonly int $port,
        private readonly string $logFile,
        mixed $process,
    ) {
        if (!is_resource($process)) {
            throw new \RuntimeException('本地 TCP 黑洞服务启动失败');
        }
        $this->process = $process;
    }

    public static function start(): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException('本地 TCP 黑洞服务无法分配端口：' . $error);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (!is_string($name) || !str_contains($name, ':')) {
            throw new \RuntimeException('本地 TCP 黑洞服务端口读取失败');
        }
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $log = sys_get_temp_dir() . '/sand-ai-blackhole-' . bin2hex(random_bytes(8)) . '.log';
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/blackhole_tcp_server.php', (string) $port],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $instance = new self($port, $log, $process);
        $instance->waitReady();
        return $instance;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    private function waitReady(): void
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(20000);
        }
        throw new \RuntimeException('本地 TCP 黑洞服务 5 秒内未就绪');
    }
}
