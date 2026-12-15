<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

final class RedisScheduleLease implements ScheduleLease
{
    private bool $released = false;

    public function __construct(
        private readonly RedisScheduleLock $lock,
        private readonly string $key,
        private readonly string $token,
    ) {
    }

    public function renew(int $ttlSeconds): bool
    {
        if ($this->released) {
            return false;
        }
        try {
            return $this->lock->renewToken($this->key, $this->token, $ttlSeconds);
        } catch (\Throwable $exception) {
            error_log('schedule lock renew 异常 ' . $exception::class . ': ' . $exception->getMessage());

            return false;
        }
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        try {
            $this->lock->releaseToken($this->key, $this->token);
        } catch (\Throwable $exception) {
            // 锁有 TTL，且数据库行锁是最终防重入兜底；释放时的 Redis 抖动
            // 不能覆盖已经完成的调度结果。
            error_log('schedule lock release 异常 ' . $exception::class . ': ' . $exception->getMessage());
        }
    }
}
