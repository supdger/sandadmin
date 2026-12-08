<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardStore;
use Sandadmin\Domain\Security\GuardSubject;

/**
 * Redis 分布式防爆破存储。每个主体一条带 TTL 的 JSON 状态，
 * 多 worker 与多实例共享同一份冷却/锁定视图；键只保存主体摘要。
 */
final class RedisGuardStore implements GuardStore
{
    private const SAVE_SCRIPT = <<<'LUA'
local key = KEYS[1]
local incoming = cjson.decode(ARGV[1])
local ttl = tonumber(incoming.ttl)
incoming.ttl = nil
local raw = redis.call('GET', key)
local merged = incoming
if raw then
  local ok, old = pcall(cjson.decode, raw)
  if ok and type(old) == 'table' then
    local old_first = tonumber(old.first_failure) or 0
    local old_last = tonumber(old.last_failure) or 0
    local new_first = tonumber(incoming.first_failure) or 0
    if new_first <= old_last then
      merged = incoming
      merged.failures = math.max(tonumber(old.failures) or 0, tonumber(incoming.failures) or 0)
      if old_first > 0 and (new_first == 0 or old_first < new_first) then
        merged.first_failure = old_first
      end
      merged.last_failure = math.max(old_last, tonumber(incoming.last_failure) or 0)
      local old_blocked = tonumber(old.blocked_until) or 0
      local new_blocked = tonumber(incoming.blocked_until) or 0
      merged.blocked_until = math.max(old_blocked, new_blocked)
      if old_blocked > new_blocked then
        merged.phase = old.phase
      elseif old_blocked == new_blocked and old.phase == 'locked' then
        merged.phase = 'locked'
      end
    end
  end
end
redis.call('SETEX', key, ttl, cjson.encode(merged))
return 1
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
        $row = json_decode($reply, true);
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

    public function save(string $kind, string $subject, GuardSubject $state, int $expiresAt): void
    {
        $ttl = $expiresAt - time();
        if ($ttl < 1) {
            $this->clear($kind, $subject);

            return;
        }
        $payload = json_encode([
            'ttl' => $ttl,
            'failures' => $state->failures,
            'first_failure' => $state->firstFailure,
            'last_failure' => $state->lastFailure,
            'blocked_until' => $state->blockedUntil,
            'phase' => $state->phase->value,
        ], JSON_THROW_ON_ERROR);
        $this->run('EVAL', [self::SAVE_SCRIPT, '1', $this->key($kind, $subject), $payload]);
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

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private static function phase(mixed $value): GuardPhase
    {
        return is_string($value) ? GuardPhase::tryFrom($value) ?? GuardPhase::Clear : GuardPhase::Clear;
    }
}
