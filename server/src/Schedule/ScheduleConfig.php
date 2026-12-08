<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

final readonly class ScheduleConfig
{
    public function __construct(
        public float $pollInterval = 1.0,
        public int $maxBatch = 20,
        public int $lockTtlSeconds = 300,
        public int $maxCatchup = 10,
        public int $drainTimeoutSeconds = 30,
    ) {
        if ($this->pollInterval < 0.1 || $this->pollInterval > 60) {
            throw new InvalidScheduleException('调度轮询间隔超出范围');
        }
        if ($this->maxBatch < 1 || $this->maxBatch > 200) {
            throw new InvalidScheduleException('调度批量上限超出范围');
        }
        if ($this->lockTtlSeconds < 5 || $this->lockTtlSeconds > 3600) {
            throw new InvalidScheduleException('调度锁 TTL 超出范围');
        }
        if ($this->maxCatchup < 1 || $this->maxCatchup > 100) {
            throw new InvalidScheduleException('漏触发补跑上限超出范围');
        }
        if ($this->drainTimeoutSeconds < 1 || $this->drainTimeoutSeconds > 300) {
            throw new InvalidScheduleException('调度停机等待时间超出范围');
        }
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            pollInterval: self::floatValue($data['poll_interval'] ?? 1.0),
            maxBatch: self::intValue($data['max_batch'] ?? 20),
            lockTtlSeconds: self::intValue($data['lock_ttl_seconds'] ?? 300),
            maxCatchup: self::intValue($data['max_catchup'] ?? 10),
            drainTimeoutSeconds: self::intValue($data['drain_timeout_seconds'] ?? 30),
        );
    }

    private static function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidScheduleException('调度配置整数项不正确');
    }

    private static function floatValue(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new InvalidScheduleException('调度配置小数项不正确');
    }
}
