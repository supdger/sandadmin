<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Resilience;

use Sandadmin\Domain\Resilience\CircuitBackend;
use Sandadmin\Domain\Resilience\CircuitGate;
use Sandadmin\Domain\Resilience\CircuitPermit;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitSnapshot;
use Sandadmin\Domain\Resilience\CircuitState;

/**
 * Redis 分布式熔断后端。许可签发、代次推进、到期清理与唯一核销都在同一
 * Lua 脚本内完成；半开许可保存在状态哈希内，重复、跨代或迟到 complete 只读
 * 快照不改窗口。键名只保存熔断器名称摘要，事件只保存成败与慢调用位标记。
 */
final class RedisCircuitBackend implements CircuitBackend
{
    private const ACQUIRE_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input.now)
local open_ms = tonumber(input.open_ms)
local permit_count = tonumber(input.permit_count)
local permit_ms = tonumber(input.permit_ms)
local ttl = tonumber(input.ttl)
local permit_id = tostring(input.permit_id)
local row = redis.call('HMGET', key, 'state', 'opened', 'generation', 'permits', 'forfeited', 'issued', 'forfeits')
local state = row[1] or 'closed'
local opened = tonumber(row[2]) or 0
local generation = tonumber(row[3]) or 0
local permits = cjson.decode(row[4] or '{}')
local forfeited = cjson.decode(row[5] or '{}')
local issued = tonumber(row[6]) or 0
local forfeits = tonumber(row[7]) or 0
if type(permits) ~= 'table' then permits = {} end
if type(forfeited) ~= 'table' then forfeited = {} end
local allowed = 0
local probe = 0
local retry = 0
local expires = 0
if state == 'open' then
  retry = opened + open_ms - now
  if retry <= 0 then
    state = 'half_open'
    generation = generation + 1
    permits = {}
    forfeited = {}
    issued = 0
    forfeits = 0
    redis.call('HSET', key, 'probes', 0, 'issued', 0, 'forfeits', 0, 'forfeited', '{}')
  else
    redis.call('HSET', key, 'touched', now)
    redis.call('PEXPIRE', key, ttl)
    return cjson.encode({allowed=0, retry=retry, state=state, probe=0, permit='', generation=generation, expires=0})
  end
end
if state == 'half_open' then
  local expired = 0
  for id, deadline in pairs(permits) do
    if tonumber(deadline) <= now then
      permits[id] = nil
      forfeited[id] = tonumber(deadline)
      expired = expired + 1
    end
  end
  forfeits = forfeits + expired
  if issued - forfeits >= permit_count then
    redis.call('HSET', key, 'permits', cjson.encode(permits), 'forfeited', cjson.encode(forfeited), 'forfeits', forfeits, 'touched', now)
    redis.call('PEXPIRE', key, ttl)
    return cjson.encode({allowed=0, retry=math.min(1000, open_ms), state=state, probe=0, permit='', generation=generation, expires=0})
  end
  expires = now + permit_ms
  permits[permit_id] = expires
  issued = issued + 1
  allowed = 1
  probe = 1
else
  expires = now + permit_ms
  permits[permit_id] = expires
  allowed = 1
end
redis.call('HSET', key, 'state', state, 'opened', opened, 'generation', generation,
  'permits', cjson.encode(permits), 'forfeited', cjson.encode(forfeited), 'issued', issued, 'forfeits', forfeits, 'touched', now)
redis.call('PEXPIRE', key, ttl)
return cjson.encode({allowed=allowed, retry=0, state=state, probe=probe, permit=permit_id, generation=generation, expires=expires})
LUA;

    private const COMPLETE_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input.now)
local success = tonumber(input.success) == 1
local slow = tonumber(input.slow) == 1
local permit_id = tostring(input.permit_id)
local permit_generation = tonumber(input.generation)
local permit_expires = tonumber(input.expires)
local is_probe = tonumber(input.probe) == 1
local failure_percent = tonumber(input.failure_percent)
local slow_percent = tonumber(input.slow_percent)
local minimum = tonumber(input.minimum)
local window = tonumber(input.window)
local open_ms = tonumber(input.open_ms)
local permit_count = tonumber(input.permit_count)
local ttl = tonumber(input.ttl)
local row = redis.call('HMGET', key, 'state', 'opened', 'generation', 'probes', 'events', 'permits', 'forfeited', 'issued', 'forfeits')
local state = row[1] or 'closed'
local opened = tonumber(row[2]) or 0
local generation = tonumber(row[3]) or 0
local probes = tonumber(row[4]) or 0
local events = cjson.decode(row[5] or '[]')
if type(events) ~= 'table' then events = {} end
local permits = cjson.decode(row[6] or '{}')
if type(permits) ~= 'table' then permits = {} end
local forfeited = cjson.decode(row[7] or '{}')
if type(forfeited) ~= 'table' then forfeited = {} end
local issued = tonumber(row[8]) or 0
local forfeits = tonumber(row[9]) or 0
for id, deadline in pairs(permits) do
  if tonumber(deadline) <= now then
    permits[id] = nil
    forfeited[id] = tonumber(deadline)
    forfeits = forfeits + 1
  end
end
local valid = permit_generation == generation and
  ((tonumber(permits[permit_id]) == permit_expires) or (tonumber(forfeited[permit_id]) == permit_expires))
if valid then
  permits[permit_id] = nil
  forfeited[permit_id] = nil
end
if valid and is_probe and (state == 'half_open' or state == 'closed') then
  if (not success) or slow then
    -- 半开关闭后同代许可仍可能已在下游飞行；迟到失败必须能重新打开，
    -- 不能被关闭时的代次推进或许可清空吞掉。
    state = 'open'
    opened = now
    generation = generation + 1
    probes = 0
    issued = 0
    forfeits = 0
    permits = {}
    forfeited = {}
  elseif state == 'half_open' then
    probes = probes + 1
    if probes >= permit_count then
      -- 关闭保留未核销许可与当前代次；迟到成功只核销，迟到失败仍能 reopen。
      state = 'closed'
      opened = 0
      probes = 0
      issued = 0
      forfeits = 0
      events = {}
    end
  end
elseif valid and (not is_probe) and state == 'closed' then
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
    generation = generation + 1
    probes = 0
    issued = 0
    forfeits = 0
    permits = {}
    forfeited = {}
  end
end
redis.call('HSET', key, 'state', state, 'opened', opened, 'generation', generation,
  'probes', probes, 'permits', cjson.encode(permits), 'forfeited', cjson.encode(forfeited), 'events', cjson.encode(events), 'issued', issued, 'forfeits', forfeits, 'touched', now)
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
local now = tonumber(input.now)
local open_ms = tonumber(input.open_ms)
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
        $permitId = bin2hex(random_bytes(16));
        $payload = json_encode([
            'now' => $this->now(),
            'open_ms' => $policy->openMs,
            'permit_count' => $policy->halfOpenPermits,
            'permit_ms' => $policy->permitMs,
            'ttl' => $this->idleMs,
            'permit_id' => $permitId,
        ], JSON_THROW_ON_ERROR);
        $reply = $this->runScript(self::ACQUIRE_SCRIPT, $this->key($name), $payload);
        $row = is_string($reply) ? json_decode($reply, true) : null;
        if (!is_array($row) || !is_numeric($row['allowed'] ?? null) || !is_numeric($row['retry'] ?? null)) {
            throw new \RuntimeException('Redis 熔断闸门返回形状不正确');
        }
        $state = $this->state($row['state'] ?? null);
        $allowed = (int) $row['allowed'] === 1;
        $probe = is_numeric($row['probe'] ?? null) && (int) $row['probe'] === 1;
        $permit = null;
        if ($allowed) {
            $generation = is_numeric($row['generation'] ?? null) ? (int) $row['generation'] : -1;
            $expires = is_numeric($row['expires'] ?? null) ? (int) $row['expires'] : -1;
            $id = is_string($row['permit'] ?? null) ? $row['permit'] : '';
            if ($generation < 0 || $expires < 0 || $id === '') {
                throw new \RuntimeException('Redis 熔断许可返回形状不正确');
            }
            $permit = new CircuitPermit($id, $generation, $expires, $probe);
        }

        return new CircuitGate($allowed, $state, max(0, (int) $row['retry']), $probe, $permit);
    }

    public function complete(string $name, CircuitPolicy $policy, bool $success, int $durationMs, CircuitPermit $permit): CircuitSnapshot
    {
        $payload = json_encode([
            'now' => $this->now(),
            'success' => $success ? 1 : 0,
            'slow' => $durationMs >= $policy->slowMs ? 1 : 0,
            'permit_id' => $permit->id,
            'generation' => $permit->generation,
            'expires' => $permit->expiresAtMs,
            'probe' => $permit->probe ? 1 : 0,
            'failure_percent' => $policy->failurePercent,
            'slow_percent' => $policy->slowPercent,
            'minimum' => $policy->minimumCalls,
            'window' => $policy->windowSize,
            'open_ms' => $policy->openMs,
            'permit_count' => $policy->halfOpenPermits,
            'ttl' => $this->idleMs,
        ], JSON_THROW_ON_ERROR);
        $reply = $this->runScript(self::COMPLETE_SCRIPT, $this->key($name), $payload);

        return $this->snapshotReply($reply);
    }

    public function snapshot(string $name, CircuitPolicy $policy): CircuitSnapshot
    {
        $payload = json_encode(['now' => $this->now(), 'open_ms' => $policy->openMs], JSON_THROW_ON_ERROR);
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
