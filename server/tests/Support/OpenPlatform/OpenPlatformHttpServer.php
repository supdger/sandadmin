<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\OpenPlatform;

/** integration 用真实本地 HTTP 收件服务；只绑定回环地址，测试结束必须 stop。 */
final class OpenPlatformHttpServer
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
        $process = proc_open([PHP_BINARY, '-S', self::hostPort($url), $router], $descriptors, $pipes, null, $env);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (!is_resource($process)) {
            throw new \RuntimeException('Webhook HTTP 测试服务启动失败');
        }
        $this->process = $process;
        $this->waitReady();
    }

    public static function start(string $secret): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException('Webhook HTTP 测试服务无法分配端口：' . $error);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (!is_string($name) || !str_contains($name, ':')) {
            throw new \RuntimeException('Webhook HTTP 测试服务端口读取失败');
        }
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $state = sys_get_temp_dir() . '/sand-open-http-' . bin2hex(random_bytes(8));
        file_put_contents($state, json_encode(['secret' => $secret, 'count' => 0], JSON_THROW_ON_ERROR));

        return new self(
            'http://127.0.0.1:' . $port,
            __DIR__ . '/webhook_test_server.php',
            ['SAND_OPEN_TEST_STATE' => $state],
            $state,
        );
    }

    public function setSecret(string $secret): void
    {
        file_put_contents($this->stateFile, json_encode(['secret' => $secret, 'count' => 0], JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /** @return list<array{valid: bool, signature: string, timestamp: string, event_id: string, delivery_id: string, body: string}> */
    public function requests(): array
    {
        $file = $this->stateFile . '.requests';
        if (!is_file($file)) {
            return [];
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $items = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $items[] = [
                    'valid' => ($row['valid'] ?? false) === true,
                    'signature' => is_string($row['signature'] ?? null) ? $row['signature'] : '',
                    'timestamp' => is_string($row['timestamp'] ?? null) ? $row['timestamp'] : '',
                    'event_id' => is_string($row['event_id'] ?? null) ? $row['event_id'] : '',
                    'delivery_id' => is_string($row['delivery_id'] ?? null) ? $row['delivery_id'] : '',
                    'body' => is_string($row['body'] ?? null) ? $row['body'] : '',
                ];
            }
        }
        return $items;
    }

    public function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
        foreach ([$this->stateFile, $this->stateFile . '.requests', $this->stateFile . '.server.log'] as $file) {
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
        throw new \RuntimeException('Webhook HTTP 测试服务 5 秒内未就绪');
    }

    private static function hostPort(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !is_int($parts['port'] ?? null)) {
            throw new \RuntimeException('Webhook HTTP 测试服务 URL 非法');
        }

        return '127.0.0.1:' . $parts['port'];
    }
}
