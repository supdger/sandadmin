<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

/**
 * Redis 单连接重试执行器：只在连接类失败时重建物理连接并重放一次
 * 幂等读/探活命令。写命令是否可重放必须由调用方自己保证，本类不替
 * 业务隐藏非幂等语义。
 */
final class RedisResilientClient
{
    private ?\Redis $redis = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $password = '',
        private readonly int $database = 0,
        private readonly float $timeoutSeconds = 1.0,
    ) {
        if (!extension_loaded('redis')) {
            throw new \RuntimeException('RedisResilientClient 需要 ext-redis');
        }
        if ($port <= 0 || $port > 65535 || $database < 0 || $timeoutSeconds <= 0.0) {
            throw new \InvalidArgumentException('Redis 连接参数非法');
        }
    }

    /** 连接断开后重连并重试一次；第二次失败原样抛出。 */
    public function ping(): bool
    {
        try {
            return self::pingResult($this->connection());
        } catch (\RedisException $first) {
            if (!$this->isConnectionFailure($first)) {
                throw $first;
            }
        }
        $this->reconnect();

        return self::pingResult($this->connection());
    }

    /** GET 是幂等读；连接失败按同一规则重放一次。 */
    public function get(string $key): ?string
    {
        try {
            return self::getResult($this->connection(), $key);
        } catch (\RedisException $first) {
            if (!$this->isConnectionFailure($first)) {
                throw $first;
            }
        }
        $this->reconnect();

        return self::getResult($this->connection(), $key);
    }

    /** SET 只在调用方确认可重放时使用；本方法不吞掉第二次失败。 */
    public function set(string $key, string $value): bool
    {
        try {
            return $this->connection()->set($key, $value) === true;
        } catch (\RedisException $first) {
            if (!$this->isConnectionFailure($first)) {
                throw $first;
            }
        }
        $this->reconnect();

        return $this->connection()->set($key, $value) === true;
    }

    /** 当前连接号，供故障演练由另一根真实连接发 CLIENT KILL。 */
    public function clientId(): int
    {
        $id = $this->connection()->rawCommand('CLIENT', 'ID');

        return is_int($id) ? $id : (is_numeric($id) ? (int) $id : 0);
    }

    private static function pingResult(\Redis $redis): bool
    {
        $result = $redis->ping();

        return $result === true || $result === '+PONG' || $result === 'PONG';
    }

    private static function getResult(\Redis $redis, string $key): ?string
    {
        $value = $redis->get($key);

        return is_string($value) ? $value : null;
    }

    private function connection(): \Redis
    {
        if (!$this->redis instanceof \Redis) {
            $this->connect();
        }
        if (!$this->redis instanceof \Redis) {
            throw new \RuntimeException('Redis 连接未建立');
        }

        return $this->redis;
    }

    private function reconnect(): void
    {
        if ($this->redis instanceof \Redis) {
            try {
                $this->redis->close();
            } catch (\Throwable) {
            }
        }
        $this->redis = null;
        $this->connect();
    }

    private function connect(): void
    {
        $redis = new \Redis();
        if (!$redis->connect($this->host, $this->port, $this->timeoutSeconds)) {
            throw new \RuntimeException('Redis 连接失败');
        }
        if ($this->password !== '' && !$redis->auth($this->password)) {
            throw new \RuntimeException('Redis 鉴权失败');
        }
        if ($this->database !== 0 && !$redis->select($this->database)) {
            throw new \RuntimeException('Redis 数据库选择失败');
        }
        $this->redis = $redis;
    }

    private function isConnectionFailure(\RedisException $error): bool
    {
        $message = strtolower($error->getMessage());
        foreach (['connection', 'broken', 'closed', 'reset', 'timeout', 'server went away', 'socket error'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
