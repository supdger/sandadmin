<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Support;

use Sandadmin\Schedule\ScheduleLease;
use Sandadmin\Schedule\ScheduleLock;

final class ArrayScheduleLock implements ScheduleLock
{
    /** @var array<string, string> */
    private array $held = [];

    public function acquire(string $key, int $ttlSeconds, string $owner): ?ScheduleLease
    {
        if (isset($this->held[$key])) {
            return null;
        }
        $token = $owner . ':' . count($this->held);
        $this->held[$key] = $token;

        return new class($this, $key, $token) implements ScheduleLease {
            public function __construct(
                private ArrayScheduleLock $lock,
                private string $key,
                private string $token,
            ) {
            }

            public function renew(int $ttlSeconds): bool
            {
                return $this->lock->renewToken($this->key, $this->token, $ttlSeconds);
            }

            public function release(): void
            {
                $this->lock->releaseToken($this->key, $this->token);
            }
        };
    }

    public function renewToken(string $key, string $token, int $ttlSeconds): bool
    {
        return ($this->held[$key] ?? null) === $token && $ttlSeconds > 0;
    }

    public function releaseToken(string $key, string $token): void
    {
        if (($this->held[$key] ?? null) === $token) {
            unset($this->held[$key]);
        }
    }

    public function isHeld(string $key): bool
    {
        return isset($this->held[$key]);
    }
}
