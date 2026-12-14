<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Schedule;

use PHPUnit\Framework\TestCase;
use Sandadmin\Schedule\RedisScheduleLock;

final class RedisScheduleLockTest extends TestCase
{
    public function testAcquireIsExclusiveAndReleaseReacquires(): void
    {
        $redis = new \ArrayObject();
        $lock = new RedisScheduleLock(self::evalLua($redis));

        $first = $lock->acquire('schedule:a', 60, 'worker-a');
        self::assertNotNull($first);
        $conflict = $lock->acquire('schedule:a', 60, 'worker-b');
        self::assertNull($conflict);

        $first->release();
        $second = $lock->acquire('schedule:a', 60, 'worker-b');
        self::assertNotNull($second);
        $second->release();
    }

    public function testDifferentKeysDoNotConflict(): void
    {
        $redis = new \ArrayObject();
        $lock = new RedisScheduleLock(self::evalLua($redis));

        $first = $lock->acquire('schedule:a', 60, 'worker-a');
        $second = $lock->acquire('schedule:b', 60, 'worker-a');
        self::assertNotNull($first);
        self::assertNotNull($second);
    }

    /**
     * @param \ArrayObject<string, string> $redis
     * @return \Closure(string, int, string, string, string): mixed
     */
    private static function evalLua(\ArrayObject $redis): \Closure
    {
        return static function (string $script, int $keys, string $key, string $token, string $ttlMs) use ($redis): int {
            if (str_contains($script, "'SET'")) {
                if ($redis->offsetExists($key)) {
                    return 0;
                }
                $redis->offsetSet($key, $token);

                return 1;
            }
            if ($redis->offsetGet($key) === $token) {
                $redis->offsetUnset($key);

                return 1;
            }

            return 0;
        };
    }
}
