<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Domain\Plugin\PluginInvalidationBusInterface;

/**
 * 内存共享失效总线实现（用于单进程测试与多 Worker 并发隔离模拟）。
 * 版本号只增不减；失效发布后，所有共享同一总线实例的 Worker 立即感知漂移。
 */
final class MemoryInvalidationBus implements PluginInvalidationBusInterface
{
    /** @var array<string, int> */
    private array $versions = [];

    private int $globalSeq = 0;

    private bool $unavailable = false;

    public function currentVersion(string $pluginCode): ?int
    {
        if ($this->unavailable) {
            throw new \RuntimeException('plugin invalidation bus is unavailable');
        }

        return $this->versions[$pluginCode] ?? null;
    }

    public function globalVersion(): int
    {
        if ($this->unavailable) {
            throw new \RuntimeException('plugin invalidation bus is unavailable');
        }

        return $this->globalSeq;
    }

    public function publishInvalidation(string $pluginCode, int $stateVersion): void
    {
        if ($this->unavailable) {
            throw new \RuntimeException('plugin invalidation bus is unavailable');
        }
        $current = $this->versions[$pluginCode] ?? 0;
        $this->versions[$pluginCode] = max($current + 1, $stateVersion);
        $this->globalSeq++;
    }

    public function setUnavailable(bool $unavailable): void
    {
        $this->unavailable = $unavailable;
    }
}
