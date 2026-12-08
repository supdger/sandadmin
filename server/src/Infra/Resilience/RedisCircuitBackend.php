<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Resilience;

use Sandadmin\Domain\Resilience\CircuitBackend;
use Sandadmin\Domain\Resilience\CircuitGate;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitSnapshot;
use Sandadmin\Domain\Resilience\CircuitState;

/**
 * Redis 分布式熔断后端。三态、窗口事件、半开名额都在同一 Lua 脚本内更新，
 * 键带空闲 TTL；键名只保存熔断器名称摘要，事件只保存成败与慢调用位标记。
 */
final class RedisCircuitBackend implements CircuitBackend
{
    private const ACQUIRE_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input[1])
local open_ms = tonumber(input[2])
local permits = tonumber(input[3])
local ttl = tonumber(input[4])
local row = redis.call('HMGET', key, 'state', 'opened', 'inflight', 'probe_since')
local state = row[1] or 'closed'
local opened = tonumber(row[2]) or 0
local inflight = tonumber(row[3]) or 0
local probe_since = tonumber(row[4]) or 0
local allowed = 0
local probe = 0
local retry = 0
if state == 'open' then
  retry = opened + open_ms - now
  if retry <= 0 then
    state = 'half_open'
    inflight = 0
    probe_since = 0
    redis.call('HSET', key, 'probes', 0)
  else
    redis.call('HSET', key, 'state', state, 'opened', opened, 'inflight', inflight, 'touched', now)
    redis.call('PEXPIRE', key, ttl)
    return {0, retry, state, 0}
  end
end
if state == 'half_open' then
  if inflight > 0 and probe_since > 0 and now - probe_since > open_ms then
    inflight = 0
    probe_since = 0
    redis.call('HSET', key, 'probes', 0)
  end
  if inflight >= permits then
    redis.call('HSET', key, 'touched', now)
    redis.call('PEXPIRE', key, ttl)
    return {0, math.min(1000, open_ms), state, 0}
  end
  inflight = inflight + 1
  probe_since = now
  allowed = 1
  probe = 1
else
  allowed = 1
end
redis.call('HSET', key, 'state', state, 'opened', opened, 'inflight', inflight, 'probe_since', probe_since, 'touched', now)
redis.call('PEXPIRE', key, ttl)
return {allowed, 0, state, probe}
LUA;

    private const COMPLETE_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input[1])
local success = tonumber(input[2]) == 1
local slow = tonumber(input[3]) == 1
local probe = tonumber(input[4]) == 1
local failure_percent = tonumber(input[5])
local slow_percent = tonumber(input[6])
local minimum = tonumber(input[7])
local window = tonumber(input[8])
local open_ms = tonumber(input[9])
local permits = tonumber(input[10])
local ttl = tonumber(input[11])
local row = redis.call('HMGET', key, 'state', 'opened', 'inflight', 'probes', 'probe_since', 'events')
local state = row[1] or 'closed'
local opened = tonumber(row[2]) or 0
local inflight = tonumber(row[3]) or 0
local probes = tonumber(row[4]) or 0
local probe_since = tonumber(row[5]) or 0
local events = cjson.decode(row[6] or '[]')
if probe and state == 'half_open' then
  inflight = math.max(0, inflight - 1)
  if (not success) or slow then
    state = 'open'
    opened = now
    inflight = 0
    probes = 0
    probe_since = 0
  else
    probes = probes + 1
    if probes >= permits then
      state = 'closed'
      opened = 0
      inflight = 0
      probes = 0
      probe_since = 0
      events = {}
    end
  end
elseif (not probe) and state == 'closed' then
  local event = 0
  if not success then event = event + 1 end
  if slow then event = event + 2 end
  table.insert(events, event)
  while #events > window do
    table.remove(events, 1)
  end
  local total = #events
  local failed = 0
  local slow_count = 0
  for index = 1, total do
    if bit.band(events[index], 1) ~= 0 then failed = failed + 1 end
    if bit.band(events[index], 2) ~= 0 then slow_count = slow_count + 1 end
  end
  if total >= minimum and (failed * 100 >= total * failure_percent or slow_count * 100 >= total * slow_percent) then
    state = 'open'
    opened = now
    inflight = 0
    probes = 0
    probe_since = 0
  end
end
redis.call('HSET', key, 'state', state, 'opened', opened, 'inflight', inflight,
  'probes', probes, 'probe_since', probe_since, 'events', cjson.encode(events), 'touched', now)
redis.call('PEXPIRE', key, ttl)
local total = #events
local failed = 0
local slow_count = 0
for index = 1, total do
  if bit.band(events[index], 1) ~= 0 then failed = failed + 1 end
  if bit.band(events[index], 2) ~= 0 then slow_count = slow_count + 1 end
end
local retry = 0
if state == 'open' then retry = math.max(0, opened + open_ms - now) end
return {state, total, failed, slow_count, retry}
LUA;

    private const SNAPSHOT_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input[1])
local open_ms = tonumber(input[2])
local row = redis.call('HMGET', key, 'state', 'opened', 'events')
local state = row[1] or 'closed'
local opened = tonumber(row[2]) or 0
local events = cjson.decode(row[3] or '[]')
local total = #events
local failed = 0
local slow_count = 0
for index = 1, total do
  if bit.band(events[index], 1) ~= 0 then failed = failed + 1 end
  if bit.band(events[index], 2) ~= 0 then slow_count = slow_count + 1 end
end
local retry = 0
if state == 'open' then retry = math.max(0, opened + open_ms - now) end
return {state, total, failed, slow_count, retry}
LUA;

    /** @var null|\Closure(string, string, string): mixed */
    private readonly ?\Closure $evalLua;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private readonly int $idleMs;

    /**
     * @param null|\Closure(string, string, string): mixed $evalLua 参数依次是脚本、键、JSON 参数
     * @param null|\Closure(): int $clock 毫秒时钟
     */
    public function __construct(
        ?\Closure $evalLua = null,
        private readonly string $keyPrefix = 'sand:circuit:',
        ?\Closure $clock = null,
        int $idleSeconds = 3600,
    ) {
        $this->evalLua = $evalLua;
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->idleMs = max(1, $idleSeconds) * 1000;
    }

    public function acquire(string $name, CircuitPolicy $policy): CircuitGate
    {
        $payload = json_encode([$this->now(), $policy->openMs, $policy->halfOpenPermits, $this->idleMs], JSON_THROW_ON_ERROR);
        $reply = $this->runScript(self::ACQUIRE_SCRIPT, $this->key($name), $payload);
        if (!is_array($reply) || count($reply) < 4 || !is_numeric($reply[0]) || !is_numeric($reply[1])) {
            throw new \RuntimeException('Redis 熔断闸门返回形状不正确');
        }
        $state = $this->state($reply[2]);

        return new CircuitGate((int) $reply[0] === 1, $state, max(0, (int) $reply[1]), is_numeric($reply[3]) && (int) $reply[3] === 1);
    }

    public function complete(string $name, CircuitPolicy $policy, bool $success, int $durationMs, bool $probe): CircuitSnapshot
    {
        $payload = json_encode([
            $this->now(),
            $success ? 1 : 0,
            $durationMs >= $policy->slowMs ? 1 : 0,
            $probe ? 1 : 0,
            $policy->failurePercent,
            $policy->slowPercent,
            $policy->minimumCalls,
            $policy->windowSize,
            $policy->openMs,
            $policy->halfOpenPermits,
            $this->idleMs,
        ], JSON_THROW_ON_ERROR);
        $reply = $this->runScript(self::COMPLETE_SCRIPT, $this->key($name), $payload);

        return $this->snapshotReply($reply);
    }

    public function snapshot(string $name, CircuitPolicy $policy): CircuitSnapshot
    {
        $payload = json_encode([$this->now(), $policy->openMs], JSON_THROW_ON_ERROR);
        $reply = $this->runScript(self::SNAPSHOT_SCRIPT, $this->key($name), $payload);

        return $this->snapshotReply($reply);
    }

    public function prune(): int
    {
        return 0;
    }

    /** @param mixed $reply */
    private function snapshotReply(mixed $reply): CircuitSnapshot
    {
        if (!is_array($reply) || count($reply) < 5) {
            throw new \RuntimeException('Redis 熔断快照返回形状不正确');
        }
        $total = is_numeric($reply[1]) ? (int) $reply[1] : 0;
        $failed = is_numeric($reply[2]) ? (int) $reply[2] : 0;
        $slow = is_numeric($reply[3]) ? (int) $reply[3] : 0;
        $retryAfter = is_numeric($reply[4]) ? max(0, (int) $reply[4]) : 0;

        return new CircuitSnapshot(
            $this->state($reply[0]),
            $total,
            $failed,
            $slow,
            $total === 0 ? 0.0 : $failed * 100 / $total,
            $total === 0 ? 0.0 : $slow * 100 / $total,
            $retryAfter,
        );
    }

    /** @param mixed $value */
    private function state(mixed $value): CircuitState
    {
        $state = is_string($value) ? CircuitState::tryFrom($value) : null;
        if (!$state instanceof CircuitState) {
            throw new \RuntimeException('Redis 熔断状态不正确');
        }

        return $state;
    }

    private function key(string $name): string
    {
        return $this->keyPrefix . hash('sha256', $name);
    }

    /** @return mixed */
    private function runScript(string $script, string $key, string $payload): mixed
    {
        if ($this->evalLua !== null) {
            return ($this->evalLua)($script, $key, $payload);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new \RuntimeException('Redis 熔断需要 support\\Redis');
        }

        return \support\Redis::rawCommand('EVAL', $script, 1, $key, $payload);
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
