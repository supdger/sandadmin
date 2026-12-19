<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

/** integration 测试用本地 HTTP 服务进程；只绑定回环地址，测试结束必须 stop。 */
final class LocalHttpServer
{
    /** @var resource|null */
    private $process = null;

    /** @param array<string, string> $env */
    private function __construct(
        public readonly string $url,
        string $router,
        array $env,
        public readonly string $stateFile,
    ) {
        $log = $stateFile . '.server.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-S', self::hostPort($url), $router],
            $descriptors,
            $pipes,
            null,
            $env,
        );
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (!is_resource($process)) {
            throw new \RuntimeException('本地 HTTP 测试服务启动失败');
        }
        $this->process = $process;
        $this->waitReady();
    }

    /** @param array<string, string> $env */
    public static function start(string $router, array $env = []): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException('本地 HTTP 测试服务无法分配端口：' . $error);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (!is_string($name) || !str_contains($name, ':')) {
            throw new \RuntimeException('本地 HTTP 测试服务端口读取失败');
        }
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $state = sys_get_temp_dir() . '/sand-ai-http-' . bin2hex(random_bytes(8));
        $env['SAND_AI_TEST_STATE'] = $state;

        return new self('http://127.0.0.1:' . $port, $router, $env, $state);
    }

    public function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
        foreach ([$this->stateFile, $this->stateFile . '.log', $this->stateFile . '.server.log'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function waitReady(): void
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $parts = parse_url($this->url);
            $port = is_array($parts) ? ($parts['port'] ?? null) : null;
            $socket = is_int($port) ? @fsockopen('127.0.0.1', $port, $errno, $error, 0.1) : false;
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(20000);
        }
        throw new \RuntimeException('本地 HTTP 测试服务 5 秒内未就绪');
    }

    private static function hostPort(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !is_int($parts['port'] ?? null)) {
            throw new \RuntimeException('本地 HTTP 测试服务 URL 非法');
        }

        return '127.0.0.1:' . $parts['port'];
    }
}
