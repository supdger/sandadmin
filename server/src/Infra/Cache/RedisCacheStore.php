<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * Redis 缓存实例读写：redis.cache 角色（allkeys-lru），与会话/锁物理分离。
 * 值前缀一字节形态标记：'V' 载荷、'N' 空值占位——JSON 首字符集合不含这两个
 * 字母，形态判别不依赖载荷内容。连接错误一律折算 unavailable，不抛给调用方；
 * 写失败只入错误监听器，由有限 TTL 收敛，不当作事故升级。
 */
final class RedisCacheStore implements CacheStore
{
    /** @var null|\Closure(string, list<string>): mixed */
    private readonly ?\Closure $command;

    /** @var \Closure(string): void */
    private readonly \Closure $errorListener;

    /**
     * @param null|\Closure(string, list<string>): mixed $command 测试注入；生产默认 redis.cache 角色连接
     * @param callable(string): void|null $errorListener 写失败/异常观测钩子
     */
    public function __construct(?\Closure $command = null, ?callable $errorListener = null)
    {
        $this->command = $command;
        $this->errorListener = $errorListener === null
            ? static function (string $message): void {
                error_log('redis cache store: ' . $message);
            }
            : \Closure::fromCallable($errorListener);
    }

    public function lookup(CacheKey $key): CacheLookup
    {
        try {
            $raw = $this->run(['GET', $key->redisKey()]);
        } catch (\Throwable) {
            return CacheLookup::unavailable();
        }
        if (!is_string($raw) || $raw === '') {
            return CacheLookup::miss();
        }
        $shape = substr($raw, 0, 1);
        $body = substr($raw, 1);
        if ($shape === 'N') {
            return CacheLookup::negativeHit('redis');
        }
        if ($shape !== 'V' || strlen($body) > CacheValue::PAYLOAD_MAX_BYTES) {
            return CacheLookup::miss();
        }
        try {
            return CacheLookup::hit(CacheValue::payload($body), 'redis');
        } catch (\InvalidArgumentException) {
            return CacheLookup::miss();
        }
    }

    public function put(CacheKey $key, CacheValue $value, int $ttlSeconds): void
    {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('缓存 TTL 必须为正整数秒');
        }
        $body = $value->isNegative() ? 'N' : 'V' . $value->raw();
        try {
            $this->run(['SET', $key->redisKey(), $body, 'EX', (string) $ttlSeconds]);
        } catch (\Throwable $error) {
            ($this->errorListener)('put 失败：' . $error->getMessage());
        }
    }

    public function delete(CacheKey $key): void
    {
        try {
            $this->run(['DEL', $key->redisKey()]);
        } catch (\Throwable $error) {
            ($this->errorListener)('delete 失败：' . $error->getMessage());
        }
    }

    /**
     * 探针键读写删自检：熔断半开用真实有 TTL 的键验证链路恢复。
     */
    public function probe(): bool
    {
        $key = 'sand:cache:probe:' . hash('sha256', 'probe' . random_bytes(8));
        try {
            $set = $this->run(['SET', $key, 'V1', 'EX', '5']);
            if (!is_string($set) || strtoupper($set) !== 'OK') {
                return false;
            }
            $got = $this->run(['GET', $key]);
            $this->run(['DEL', $key]);

            return $got === 'V1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param list<string> $args */
    private function run(array $args): mixed
    {
        if ($this->command instanceof \Closure) {
            return ($this->command)($args[0], array_slice($args, 1));
        }
        if (!class_exists(\support\Redis::class)) {
            throw new \RuntimeException('Redis 缓存需要 support\\Redis');
        }

        return \support\Redis::connection('cache')->rawCommand(...$args);
    }
}
