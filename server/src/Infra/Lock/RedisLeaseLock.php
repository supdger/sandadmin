<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * Redis 租约锁：仅承接 cache.rebuild:<digest> 一类可容忍重复的缓存重建。
 * SET NX PX 拿锁，Lua 比较 token 后续租或释放；超时和 Redis 主备转换
 * 结果不明时本次无可用锁。严格写保护禁止用它——那是数据库租约的职责。
 */
final class RedisLeaseLock
{
    public const DEFAULT_TTL_MS = 5000;
    public const MIN_TTL_MS = 1000;
    public const MAX_TTL_MS = 30000;

    private const RELEASE_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    private const RENEW_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('PEXPIRE', KEYS[1], tonumber(ARGV[2]))
end
return 0
LUA;

    /** @var null|\Closure(string, list<string>): mixed */
    private readonly ?\Closure $command;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param null|\Closure(string, list<string>): mixed $command 测试注入；
     *        生产默认 redis.lock 角色的 support\Redis 连接
     * @param callable(): float|null $monotonicClock 单调时钟（秒）
     */
    public function __construct(
        private readonly LockRegistry $registry,
        private readonly string $ownerId,
        ?\Closure $command = null,
        ?callable $monotonicClock = null,
    ) {
        if (strlen($ownerId) !== 32) {
            throw new \InvalidArgumentException('owner_id 必须恰 32 字符');
        }
        $this->command = $command;
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
    }

    /**
     * 尝试拿锁；已被占用或结果不明都返回 null（本次无可用锁）。
     */
    public function tryAcquire(LockResource $resource, int $ttlMs = self::DEFAULT_TTL_MS): ?RedisLease
    {
        $this->assertResource($resource);
        if ($ttlMs < self::MIN_TTL_MS || $ttlMs > self::MAX_TTL_MS) {
            throw new \InvalidArgumentException('Redis 租约 ttlMs 超出 1000-30000ms 范围');
        }
        $token = random_bytes(32);
        // value = owner + token 拼接，Lua 比较整串，续租释放都只认原凭证
        $value = $this->ownerId . $token;
        try {
            $reply = $this->run(['SET', $this->redisKey($resource), $value, 'NX', 'PX', (string) $ttlMs]);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($reply) || strtoupper($reply) !== 'OK') {
            return null;
        }

        return RedisLease::create($resource, $this->ownerId, $token, $ttlMs, ($this->clock)());
    }

    /**
     * 续租：token 不匹配或结果不明抛 LockUnavailable，调用方按无锁处理。
     */
    public function renew(RedisLease $lease, int $ttlMs = self::DEFAULT_TTL_MS): RedisLease
    {
        if ($lease->expired(($this->clock)())) {
            throw new LockUnavailable('expired', '本地保守截止已过，不得续租 Redis 锁');
        }
        $reply = $this->runScript(
            self::RENEW_SCRIPT,
            $this->redisKey($lease->resource()),
            [$this->ownerId . $lease->token(), (string) $ttlMs],
        );
        if (!is_int($reply) && !(is_string($reply) && ctype_digit($reply))) {
            throw new LockUnavailable('grant_unknown', 'Redis 锁续租返回形状非法');
        }
        if ((int) $reply !== 1) {
            throw new LockUnavailable('fence_mismatch', 'Redis 锁续租 token 不匹配');
        }

        return RedisLease::create($lease->resource(), $lease->ownerId(), $lease->token(), $ttlMs, ($this->clock)());
    }

    /**
     * 释放：只有 token 匹配才删键；结果不明抛错且不当作已释放。
     */
    public function release(RedisLease $lease): void
    {
        $reply = $this->runScript(
            self::RELEASE_SCRIPT,
            $this->redisKey($lease->resource()),
            [$this->ownerId . $lease->token()],
        );
        if (!is_int($reply) && !(is_string($reply) && ctype_digit($reply))) {
            throw new LockUnavailable('release_unknown', 'Redis 锁释放返回形状非法');
        }
        if ((int) $reply !== 1 && (int) $reply !== 0) {
            throw new LockUnavailable('release_unknown', 'Redis 锁释放返回形状非法');
        }
    }

    private function assertResource(LockResource $resource): void
    {
        $registered = $this->registry->resource($resource->key());
        if ($registered->backend() !== LockResource::BACKEND_REDIS || $resource->backend() !== LockResource::BACKEND_REDIS) {
            throw new LockUnavailable('cross_backend', '资源权威后端不是 Redis：' . $resource->key());
        }
    }

    private function redisKey(LockResource $resource): string
    {
        return 'sand:lock:' . hash('sha256', $resource->key());
    }

    /** @param list<string> $args */
    private function run(array $args): mixed
    {
        if ($this->command instanceof \Closure) {
            return ($this->command)((string) $args[0], array_slice($args, 1));
        }
        if (!class_exists(\support\Redis::class)) {
            throw new LockUnavailable('grant_unknown', 'Redis 租约需要 support\\Redis');
        }

        return \support\Redis::connection('lock')->rawCommand(...$args);
    }

    /** @param list<string> $argv */
    private function runScript(string $script, string $key, array $argv): mixed
    {
        if ($this->command instanceof \Closure) {
            return ($this->command)('EVAL', [$script, '1', $key, ...$argv]);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new LockUnavailable('grant_unknown', 'Redis 租约需要 support\\Redis');
        }

        return \support\Redis::connection('lock')->rawCommand('EVAL', $script, 1, $key, ...$argv);
    }
}
