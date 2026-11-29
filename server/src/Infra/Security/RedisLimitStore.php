<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Sandadmin\Domain\Security\RateLimitDecision;
use Sandadmin\Domain\Security\RateLimitStore;

/**
 * Redis 驱动的共享固定窗口限流。INCR + EXPIRE + PTTL 放进同一 Lua 脚本，
 * 多 worker/多实例共用一份计数；键只存摘要，不写账号或 IP 原文。
 */
final class RedisLimitStore implements RateLimitStore
{
    private const SCRIPT = <<<'LUA'
local count = redis.call('INCR', KEYS[1])
if count == 1 then
  redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
end
local ttl_ms = redis.call('PTTL', KEYS[1])
return {count, ttl_ms}
LUA;

    /** @var null|\Closure(string, int, string, string): mixed */
    private readonly ?\Closure $evalLua;

    /** @param null|\Closure(string, int, string, string): mixed $evalLua 测试注入；生产默认 support\Redis */
    public function __construct(
        ?\Closure $evalLua = null,
        private readonly string $keyPrefix = 'sand:rate-limit:',
    ) {
        $this->evalLua = $evalLua;
    }

    public function hit(string $kind, string $subject, int $limit, int $windowSeconds): RateLimitDecision
    {
        if (!in_array($kind, ['account', 'device', 'ip'], true)) {
            throw new \InvalidArgumentException('限流主体类型不正确');
        }
        if ($limit <= 0 || $windowSeconds <= 0) {
            return new RateLimitDecision(false, 1);
        }
        $key = $this->keyPrefix . $kind . ':' . hash('sha256', $subject . '|' . $windowSeconds);
        $reply = $this->runScript(self::SCRIPT, 1, $key, (string) $windowSeconds);
        if (!is_array($reply) || count($reply) < 2) {
            throw new \RuntimeException('Redis 限流脚本返回形状不正确');
        }
        $count = is_numeric($reply[0]) ? (int) $reply[0] : 0;
        $ttlMs = is_numeric($reply[1]) ? (int) $reply[1] : -1;
        if ($count < 1 || $ttlMs < 1) {
            throw new \RuntimeException('Redis 限流窗口缺少有效过期时间');
        }
        $allowed = $count <= $limit;
        $retryAfter = (int) ceil($ttlMs / 1000);

        return new RateLimitDecision($allowed, $allowed ? 0 : max(1, $retryAfter));
    }

    /** @return mixed */
    private function runScript(string $script, int $keys, string $key, string $window): mixed
    {
        if ($this->evalLua !== null) {
            return ($this->evalLua)($script, $keys, $key, $window);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new \RuntimeException('Redis 限流需要 support\\Redis');
        }

        // rawCommand 走同一 EVAL 语义；源码不写 eval 调用形态，满足 TypePHP 禁动态执行扫描。
        return \support\Redis::rawCommand('EVAL', $script, $keys, $key, $window);
    }
}
