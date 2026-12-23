<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 生命周期执行租约与心跳策略（对应 config/locks.php 的 lifecycle 段）。
 * 所有时间阈值采用毫秒，单飞竞争强制不排队。
 */
final class LifecycleLeasePolicy
{
    public const DEFAULT_TTL_MS = 30000;
    public const DEFAULT_RENEW_MS = 5000;
    public const DEFAULT_HEARTBEAT_MS = 5000;
    public const DEFAULT_WARN_MS = 15000;
    public const DEFAULT_WAIT_MS = 5000;

    public const LIFECYCLE_RESOURCE = 'host.plugin.lifecycle';
    public const RELEASE_RESOURCE = 'host.plugin.release';

    public function __construct(
        public readonly int $ttlMs = self::DEFAULT_TTL_MS,
        public readonly int $renewIntervalMs = self::DEFAULT_RENEW_MS,
        public readonly int $heartbeatIntervalMs = self::DEFAULT_HEARTBEAT_MS,
        public readonly int $heartbeatWarnMs = self::DEFAULT_WARN_MS,
        public readonly int $migrationWaitMs = self::DEFAULT_WAIT_MS,
        public readonly bool $allowQueue = false,
    ) {
        if ($ttlMs < DatabaseLeaseLock::MIN_TTL_MS || $ttlMs > DatabaseLeaseLock::MAX_TTL_MS) {
            throw new \InvalidArgumentException('生命周期租约 ttl_ms 必须在 5000–60000ms 范围内');
        }
        if ($renewIntervalMs <= 0 || $renewIntervalMs >= $ttlMs) {
            throw new \InvalidArgumentException('续租周期必须为正且小于租约 TTL');
        }
        if ($heartbeatIntervalMs <= 0 || $heartbeatIntervalMs >= $heartbeatWarnMs) {
            throw new \InvalidArgumentException('心跳周期必须为正且小于心跳告警阈值');
        }
        if ($heartbeatWarnMs >= $ttlMs) {
            throw new \InvalidArgumentException('心跳告警阈值必须小于租约 TTL');
        }
        if ($migrationWaitMs <= 0 || $migrationWaitMs > $ttlMs) {
            throw new \InvalidArgumentException('迁移元数据锁等待上限必须为正且不超过租约 TTL');
        }
        if ($allowQueue) {
            throw new \InvalidArgumentException('生命周期单飞竞争按契约禁止排队，allow_queue 必须为 false');
        }
    }

    public static function defaults(): self
    {
        return new self();
    }

    /** @param array<array-key, mixed> $config */
    public static function fromArray(array $config): self
    {
        $ttlMs = self::readInt($config, 'ttl_ms', self::DEFAULT_TTL_MS);
        $renewMs = self::readInt($config, 'renew_interval_ms', self::DEFAULT_RENEW_MS);
        $heartbeatMs = self::readInt($config, 'heartbeat_interval_ms', self::DEFAULT_HEARTBEAT_MS);
        $warnMs = self::readInt($config, 'heartbeat_warn_ms', self::DEFAULT_WARN_MS);
        $waitMs = self::readInt($config, 'migration_wait_ms', self::DEFAULT_WAIT_MS);
        $allowQueue = $config['allow_queue'] ?? false;
        if (!is_bool($allowQueue)) {
            throw new \InvalidArgumentException('allow_queue 必须为布尔值');
        }

        return new self($ttlMs, $renewMs, $heartbeatMs, $warnMs, $waitMs, $allowQueue);
    }

    /** @param array<array-key, mixed> $config */
    private static function readInt(array $config, string $key, int $fallback): int
    {
        if (!array_key_exists($key, $config)) {
            return $fallback;
        }
        $raw = $config[$key];
        if (!is_int($raw)) {
            throw new \InvalidArgumentException('策略字段必须为整数：' . $key);
        }

        return $raw;
    }
}
