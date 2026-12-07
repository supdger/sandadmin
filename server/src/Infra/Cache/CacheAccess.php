<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

use Sandadmin\Infra\Lock\RedisLeaseLock;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;

/**
 * cache-aside 装配：健康态走 Redis 命中直返；miss 经固定 Redis 重建锁，
 * 只有锁持有者允许访问源并回填，争用者最多等 50ms 复查一次，继续 miss
 * 按 503 结束。Redis 熔断 open 时走 DB 兜底（仅白名单预热键），故障期间
 * 任何路径都不访问源表——loader 只在 Redis 健康且持有重建锁时调用。
 */
final class CacheAccess
{
    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     * @param callable(int): void|null $sleepMicroseconds 测试注入睡眠
     */
    public function __construct(
        private readonly RedisCacheStore $redis,
        private readonly RedisLeaseLock $rebuildLock,
        private readonly CacheCircuit $circuit,
        private readonly ?FallbackCache $fallback,
        private readonly int $ttlSeconds = 300,
        private readonly int $nullTtlSeconds = 60,
        ?callable $monotonicClock = null,
        ?callable $sleepMicroseconds = null,
    ) {
        if ($ttlSeconds < 10 || $ttlSeconds > 86400) {
            throw new \InvalidArgumentException('缓存 TTL 超出 10-86400 秒范围');
        }
        if ($nullTtlSeconds < 5 || $nullTtlSeconds > 120 || $nullTtlSeconds >= $ttlSeconds) {
            throw new \InvalidArgumentException('空值 TTL 必须在 5-120 秒且小于正值 TTL');
        }
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
        $this->sleep = $sleepMicroseconds === null
            ? static function (int $microseconds): void {
                usleep($microseconds);
            }
            : \Closure::fromCallable($sleepMicroseconds);
    }

    /**
     * 普通 cache-aside 入口。loader 仅在 Redis 健康且本请求持有重建锁时调用；
     * 其余任何路径——熔断、争用失败、兜底——都不允许触源。
     *
     * @param callable(): ?string $load 回源加载，返回 JSON 载荷或 null（空值占位）
     */
    public function remember(CacheKey $key, callable $load): CacheLookup
    {
        return $this->resolve($key, null, $load);
    }

    /**
     * 白名单键入口：熔断 open 时允许 DB 兜底；键版本错配自然 miss 且不回源。
     *
     * @param callable(): ?string $load
     */
    public function rememberPrepared(PreparedCacheKey $prepared, callable $load): CacheLookup
    {
        return $this->resolve($prepared->key(), $prepared, $load);
    }

    /** @param callable(): ?string $load */
    private function resolve(CacheKey $key, ?PreparedCacheKey $prepared, callable $load): CacheLookup
    {
        $circuitState = $this->circuit->state();
        if ($circuitState === CacheCircuit::OPEN) {
            return $this->fallbackLookup($prepared);
        }
        if ($circuitState === CacheCircuit::HALF_OPEN && !$this->circuit->canProbe()) {
            return $this->fallbackLookup($prepared);
        }
        if ($circuitState === CacheCircuit::HALF_OPEN) {
            $this->circuit->reportProbeStarted();
        }

        $lookup = $this->redis->lookup($key);
        if ($lookup->status() === CacheLookup::UNAVAILABLE) {
            $this->circuit->reportFailure();

            return $this->fallbackLookup($prepared);
        }
        if ($lookup->isHit()) {
            $this->circuit->reportSuccess();

            return $lookup;
        }
        // miss：重建锁持有者才允许访问源；恢复窗口内限速防风暴
        if (!$this->circuit->allowRebuild()) {
            return CacheLookup::unavailable();
        }
        $digest = bin2hex($key->digest());
        $resource = LockResource::create('cache.rebuild:' . $digest, LockResource::BACKEND_REDIS);
        try {
            $lease = $this->rebuildLock->tryAcquire($resource);
        } catch (LockUnavailable) {
            $lease = null;
        }
        if ($lease === null) {
            // 争用者：最多等 50ms 复查一次，继续 miss 按 503 结束
            ($this->sleep)(50_000);
            $retry = $this->redis->lookup($key);
            if ($retry->isHit()) {
                $this->circuit->reportSuccess();

                return $retry;
            }
            if ($retry->status() === CacheLookup::UNAVAILABLE) {
                $this->circuit->reportFailure();

                return $this->fallbackLookup($prepared);
            }

            return CacheLookup::unavailable();
        }
        try {
            $payload = $load();
            if ($payload === null) {
                $value = CacheValue::negative();
                $ttl = $this->jitter($this->nullTtlSeconds);
            } else {
                $value = CacheValue::payload($payload);
                $ttl = $this->jitter($this->ttlSeconds);
            }
            $this->redis->put($key, $value, $ttl);
        } finally {
            try {
                $this->rebuildLock->release($lease);
            } catch (LockUnavailable) {
                // 释放失败由锁 TTL 收敛，不影响已完成的回填
            }
        }
        $this->circuit->reportSuccess();

        return CacheLookup::hit($value, 'source');
    }

    private function fallbackLookup(?PreparedCacheKey $prepared): CacheLookup
    {
        if (!$prepared instanceof PreparedCacheKey || !$this->fallback instanceof FallbackCache) {
            return CacheLookup::unavailable();
        }

        return $this->fallback->lookup($prepared);
    }

    /** 独立均匀 ±5% 抖动，取整后最少一秒。 */
    private function jitter(int $ttlSeconds): int
    {
        $factor = 0.95 + (random_int(0, 1000) / 1000) * 0.1;

        return max(1, (int) round($ttlSeconds * $factor));
    }
}
