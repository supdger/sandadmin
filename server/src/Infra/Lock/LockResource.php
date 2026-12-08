<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 锁资源：登记键与权威后端的不可变配对。同一资源终身只属于登记时
 * 选定的后端；后端取值 database/redis/advisory，分别对应数据库租约、
 * Redis 租约与同会话咨询锁。
 */
final class LockResource
{
    public const BACKEND_DATABASE = 'database';
    public const BACKEND_REDIS = 'redis';
    public const BACKEND_ADVISORY = 'advisory';

    private const KEY_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]*$/';

    private function __construct(
        private readonly string $key,
        private readonly string $backend,
    ) {
    }

    public static function create(string $key, string $backend): self
    {
        if (strlen($key) > 128 || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException('锁资源键非法：' . $key);
        }
        if (!in_array($backend, [self::BACKEND_DATABASE, self::BACKEND_REDIS, self::BACKEND_ADVISORY], true)) {
            throw new \InvalidArgumentException('锁资源后端非法：' . $backend);
        }

        return new self($key, $backend);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function backend(): string
    {
        return $this->backend;
    }

    public function isDatabase(): bool
    {
        return $this->backend === self::BACKEND_DATABASE;
    }
}
