<?php

declare(strict_types=1);

namespace Sandadmin\Infra\Security;

use Sandadmin\Module\OpenPlatform\ReplayCache;

/** Redis 共享防重放：SET NX PX 原子占位，键只存摘要；客户端成功状态可返 OK 或 true，故障直接抛错，验签 fail-closed。 */
final class RedisReplayCache implements ReplayCache
{
    /** @param null|\Closure(string, list<string>): mixed $command 测试注入；生产默认 support\Redis */
    public function __construct(
        private readonly ?\Closure $command = null,
        private readonly string $keyPrefix = 'sand:open-replay:',
    ) {
    }

    public function reserve(string $digest, int $ttlSeconds, \DateTimeImmutable $now): bool
    {
        unset($now);
        $key = $this->keyPrefix . $digest;
        $args = [$key, '1', 'PX', (string) (max(1, $ttlSeconds) * 1000), 'NX'];
        $reply = $this->run('SET', $args);
        return $reply === 'OK' || $reply === true;
    }

    /** @param list<string> $args */
    private function run(string $command, array $args): mixed
    {
        if ($this->command !== null) {
            return ($this->command)($command, $args);
        }
        if (!class_exists(\support\Redis::class)) {
            throw new \RuntimeException('Redis 防重放需要 support\\Redis');
        }
        return \support\Redis::rawCommand($command, ...$args);
    }
}
