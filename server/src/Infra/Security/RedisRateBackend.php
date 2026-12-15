<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Sandadmin\Domain\Security\RateAlgorithm;
use Sandadmin\Domain\Security\RateBackend;
use Sandadmin\Domain\Security\RateOutcome;
use Sandadmin\Domain\Security\RateRule;

/**
 * Redis 分布式限流后端。两种算法都封装在单个 Lua 脚本里执行，
 * 多 worker 与多实例读到同一份原子状态；键只保存主体摘要。
 */
final class RedisRateBackend implements RateBackend
{
    private const SLIDING_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input[1])
local window = tonumber(input[2])
local limit = tonumber(input[3])
local cost = tonumber(input[4])
redis.call('ZREMRANGEBYSCORE', key, 0, now - window)
local count = redis.call('ZCARD', key)
local allowed = 0
local retry = 0
if count + cost <= limit then
  allowed = 1
  for index = 1, cost do
    local sequence = redis.call('INCR', key .. ':seq')
    redis.call('ZADD', key, now, now .. ':' .. sequence .. ':' .. index)
  end
  redis.call('PEXPIRE', key .. ':seq', window + 1000)
  count = count + cost
else
  local expire_count = math.max(1, count + cost - limit)
  local rows = redis.call('ZRANGE', key, 0, math.min(expire_count, count) - 1, 'WITHSCORES')
  if #rows >= 2 then
    retry = math.max(1, math.ceil((tonumber(rows[#rows]) + window - now) / 1000))
  else
    retry = math.ceil(window / 1000)
  end
end
redis.call('PEXPIRE', key, window + 1000)
local first = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
local reset = math.ceil((now + window) / 1000)
if #first >= 2 then
  reset = math.ceil((tonumber(first[2]) + window) / 1000)
end
return {allowed, math.max(0, limit - count), retry, reset}
LUA;

    private const TOKEN_SCRIPT = <<<'LUA'
local input = cjson.decode(ARGV[1])
local key = KEYS[1]
local now = tonumber(input[1])
local window = tonumber(input[2])
local capacity = tonumber(input[3])
local cost = tonumber(input[4])
local row = redis.call('HMGET', key, 'tokens', 'updated')
local tokens = tonumber(row[1]) or capacity
local updated = tonumber(row[2]) or now
local rate = capacity / window
tokens = math.min(capacity, tokens + math.max(0, now - updated) * rate)
local allowed = 0
local retry = 0
if tokens >= cost then
  allowed = 1
  tokens = tokens - cost
else
  retry = math.max(1, math.ceil((cost - tokens) / rate / 1000))
end
redis.call('HMSET', key, 'tokens', tokens, 'updated', now)
local full_ms = 0
if tokens < capacity then
  full_ms = math.ceil((capacity - tokens) / rate)
end
redis.call('PEXPIRE', key, math.max(1000, full_ms + window))
return {allowed, math.floor(tokens), retry, math.ceil((now + full_ms) / 1000)}
LUA;

    /** @var null|\Closure(string, string, string): mixed */
    private readonly ?\Closure $evalLua;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param null|\Closure(string, string, string): mixed $evalLua 参数依次是脚本、键、JSON 参数
     * @param null|\Closure(): int $clock 毫秒时钟
     */
    public function __construct(
        ?\Closure $evalLua = null,
        private readonly string $keyPrefix = 'sand:rate-v2:',
        ?\Closure $clock = null,
    ) {
        $this->evalLua = $evalLua;
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    public function consume(string $key, RateRule $rule, int $cost = 1): RateOutcome
    {
        if ($cost < 1) {
            throw new \InvalidArgumentException('限流成本必须为正数');
        }
        $payload = json_encode([
            ($this->clock)(),
            $rule->windowSeconds * 1000,
            $rule->limit,
            $cost,
        ], JSON_THROW_ON_ERROR);
        $script = match ($rule->algorithm) {
            RateAlgorithm::SlidingWindow => self::SLIDING_SCRIPT,
            RateAlgorithm::TokenBucket => self::TOKEN_SCRIPT,
        };
        $reply = $this->runScript($script, $this->keyPrefix . hash('sha256', $key), $payload);
        if (!is_array($reply) || count($reply) < 4) {
            throw new \RuntimeException('Redis 限流脚本返回形状不正确');
        }
        $allowed = is_numeric($reply[0]) && (int) $reply[0] === 1;
        $remaining = is_numeric($reply[1]) ? max(0, (int) $reply[1]) : 0;
        $retryAfter = is_numeric($reply[2]) ? max(0, (int) $reply[2]) : 0;
        $reset = is_numeric($reply[3]) ? max(0, (int) $reply[3]) : 0;

        return new RateOutcome($allowed, $rule, $remaining, $retryAfter, $reset);
    }

    public function prune(): int
    {
        return 0;
    }

    /** @return mixed */
    private function runScript(string $script, string $key, string $payload): mixed
    {
        if ($this->evalLua !== null) {
            return ($this->evalLua)($script, $key, $payload);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new \RuntimeException('Redis 限流需要 support\\Redis');
        }

        return \support\Redis::rawCommand('EVAL', $script, 1, $key, $payload);
    }
}
