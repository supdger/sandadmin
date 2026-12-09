<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Domain\Security\GuardStore;
use Sandadmin\Domain\Security\GuardSubject;

/**
 * Redis 分布式防爆破存储。失败递增、窗口重置与冷却/锁定推进全部在同一个
 * Lua 脚本里完成；并发调用按 Redis 单脚本原子性各自加一，不用最大值覆盖。
 * 每个主体一条带 TTL 的 JSON 状态，键只保存主体摘要。
 */
final class RedisGuardStore implements GuardStore
{
    private const FAILURE_SCRIPT = <<<'LUA'
local key = KEYS[1]
local input = cjson.decode(ARGV[1])
local now = tonumber(input.now)
local failure_threshold = tonumber(input.failure_threshold)
local lock_threshold = tonumber(input.lock_threshold)
local base_cooldown = tonumber(input.base_cooldown)
local max_cooldown = tonumber(input.max_cooldown)
local lock_seconds = tonumber(input.lock_seconds)
local window_seconds = tonumber(input.window_seconds)
local can_lock = tonumber(input.can_lock) == 1
local ttl = tonumber(input.ttl)
local failures = 0
local first_failure = 0
local last_failure = 0
local blocked_until = 0
local raw = redis.call('GET', key)
if raw then
  local ok, old = pcall(cjson.decode, raw)
  if ok and type(old) == 'table' then
    failures = tonumber(old.failures) or 0
    first_failure = tonumber(old.first_failure) or 0
    last_failure = tonumber(old.last_failure) or 0
    blocked_until = tonumber(old.blocked_until) or 0
  else
    return redis.error_reply('invalid login guard state')
  end
end
if last_failure > 0 and now - last_failure >= window_seconds and blocked_until <= now then
  failures = 0
  first_failure = 0
  blocked_until = 0
end
if failures == 0 or first_failure == 0 then
  first_failure = now
end
failures = failures + 1
last_failure = now
local phase = 'clear'
blocked_until = 0
if can_lock and failures >= lock_threshold then
  phase = 'locked'
  blocked_until = now + lock_seconds
elseif failures >= failure_threshold then
  local exponent = math.min(16, failures - failure_threshold)
  local cooldown = math.min(max_cooldown, base_cooldown * (2 ^ exponent))
  phase = 'cooling'
  blocked_until = now + cooldown
end
local state = {
  failures = failures,
  first_failure = first_failure,
  last_failure = last_failure,
  blocked_until = blocked_until,
  phase = phase
}
redis.call('SETEX', key, ttl, cjson.encode(state))
return cjson.encode(state)
LUA;

    /** @var null|\Closure(string, list<string>): mixed */
    private readonly ?\Closure $command;

    /** @param null|\Closure(string, list<string>): mixed $command 测试注入；生产默认 support\Redis */
    public function __construct(
        ?\Closure $command = null,
        private readonly string $keyPrefix = 'sand:login-guard:',
    ) {
        $this->command = $command;
    }

    public function load(string $kind, string $subject): GuardSubject
    {
        $reply = $this->run('GET', [$this->key($kind, $subject)]);
        if (!is_string($reply) || $reply === '') {
            return GuardSubject::empty();
        }

        return $this->subjectFromJson($reply);
    }

    public function recordFailure(
        string $kind,
        string $subject,
        GuardPolicy $policy,
        bool $canLock,
        int $now,
        int $expiresAt,
    ): GuardSubject {
        $ttl = $expiresAt - $now;
        if ($ttl < 1) {
            $this->clear($kind, $subject);

            return GuardSubject::empty();
        }
        $payload = json_encode([
            'now' => $now,
            'failure_threshold' => $policy->failureThreshold,
            'lock_threshold' => $policy->lockThreshold,
            'base_cooldown' => $policy->baseCooldownSeconds,
            'max_cooldown' => $policy->maxCooldownSeconds,
            'lock_seconds' => $policy->lockSeconds,
            'window_seconds' => $policy->windowSeconds,
            'can_lock' => $canLock ? 1 : 0,
            'ttl' => $ttl,
        ], JSON_THROW_ON_ERROR);
        $reply = $this->run('EVAL', [self::FAILURE_SCRIPT, '1', $this->key($kind, $subject), $payload]);
        if (!is_string($reply)) {
            throw new \RuntimeException('Redis 防爆破递增返回形状不正确');
        }

        return $this->subjectFromJson($reply);
    }

    public function clear(string $kind, string $subject): void
    {
        $this->run('DEL', [$this->key($kind, $subject)]);
    }

    public function prune(): int
    {
        return 0;
    }

    private function key(string $kind, string $subject): string
    {
        return $this->keyPrefix . hash('sha256', $kind . '|' . $subject);
    }

    /** @param list<string> $args @return mixed */
    private function run(string $command, array $args): mixed
    {
        if ($this->command !== null) {
            return ($this->command)($command, $args);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new \RuntimeException('Redis 防爆破需要 support\\Redis');
        }
        if (count($args) === 1) {
            return \support\Redis::rawCommand($command, $args[0]);
        }
        if (count($args) === 2) {
            return \support\Redis::rawCommand($command, $args[0], $args[1]);
        }
        if (count($args) === 3) {
            return \support\Redis::rawCommand($command, $args[0], $args[1], $args[2]);
        }
        if (count($args) === 4) {
            return \support\Redis::rawCommand($command, $args[0], $args[1], $args[2], $args[3]);
        }

        throw new \InvalidArgumentException('Redis 命令参数数量不正确');
    }

    private function subjectFromJson(string $json): GuardSubject
    {
        $row = json_decode($json, true);
        if (!is_array($row)) {
            throw new \RuntimeException('Redis 防爆破状态不是有效 JSON');
        }

        return new GuardSubject(
            self::integer($row['failures'] ?? 0),
            self::integer($row['first_failure'] ?? 0),
            self::integer($row['last_failure'] ?? 0),
            self::integer($row['blocked_until'] ?? 0),
            self::phase($row['phase'] ?? null),
        );
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private static function phase(mixed $value): GuardPhase
    {
        return is_string($value) ? GuardPhase::tryFrom($value) ?? GuardPhase::Clear : GuardPhase::Clear;
    }
}
