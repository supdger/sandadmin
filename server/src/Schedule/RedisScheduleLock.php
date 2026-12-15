<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/**
 * Redis 分布式调度锁。SET NX PX 与按令牌解锁都放进 Lua，
 * 多 webman 进程/多机器共用同一互斥语义；键不含调度载荷。
 */
final class RedisScheduleLock implements ScheduleLock
{
    private const ACQUIRE_SCRIPT = <<<'LUA'
if redis.call('SET', KEYS[1], ARGV[1], 'PX', ARGV[2], 'NX') then
  return 1
end
return 0
LUA;

    private const RELEASE_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    private const RENEW_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('PEXPIRE', KEYS[1], ARGV[2])
end
return 0
LUA;

    /** @var null|\Closure(string, int, string, string, string): mixed */
    private readonly ?\Closure $evalLua;

    /** @param null|\Closure(string, int, string, string, string): mixed $evalLua 测试注入；生产默认 support\Redis */
    public function __construct(
        ?\Closure $evalLua = null,
        private readonly string $keyPrefix = 'sand:schedule-lock:',
    ) {
        $this->evalLua = $evalLua;
    }

    public function acquire(string $key, int $ttlSeconds, string $owner): ?ScheduleLease
    {
        if ($ttlSeconds < 1) {
            throw new InvalidScheduleException('调度锁 TTL 必须是正整数秒');
        }
        if ($owner === '') {
            throw new InvalidScheduleException('调度锁持有者不能为空');
        }
        $token = $owner . ':' . bin2hex(random_bytes(16));
        $reply = $this->runScript(self::ACQUIRE_SCRIPT, $this->key($key), $token, (string) ($ttlSeconds * 1000));
        if (!is_numeric($reply) || (int) $reply !== 1) {
            return null;
        }

        return new RedisScheduleLease($this, $this->key($key), $token);
    }

    public function renewToken(string $key, string $token, int $ttlSeconds): bool
    {
        if ($ttlSeconds < 1) {
            throw new InvalidScheduleException('调度锁 TTL 必须是正整数秒');
        }
        $reply = $this->runScript(self::RENEW_SCRIPT, $key, $token, (string) ($ttlSeconds * 1000));

        return is_numeric($reply) && (int) $reply === 1;
    }

    public function releaseToken(string $key, string $token): void
    {
        $this->runScript(self::RELEASE_SCRIPT, $key, $token, '0');
    }

    /** @return mixed */
    private function runScript(string $script, string $key, string $token, string $ttlMs): mixed
    {
        if ($this->evalLua !== null) {
            return ($this->evalLua)($script, 1, $key, $token, $ttlMs);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new InvalidScheduleException('Redis 调度锁需要 support\\Redis');
        }

        return \support\Redis::rawCommand('EVAL', $script, 1, $key, $token, $ttlMs);
    }

    private function key(string $key): string
    {
        if ($key === '' || strlen($key) > 180) {
            throw new InvalidScheduleException('调度锁键不正确');
        }

        return $this->keyPrefix . hash('sha256', $key);
    }
}
