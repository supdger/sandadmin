<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginInvalidationBusInterface;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Plugin\PluginStateStoreInterface;

/**
 * 统一插件执行资格判定与多 Worker 即时失效服务（0 延迟停用底线）。
 *
 * 一致性策略：
 * - 不使用时间 TTL 放行安全关键判定；进程内缓存只与权威 stateVersion 绑定。
 * - 若配置共享失效总线：每次判定先核对共享版本；总线不可达、无记录或版本漂移时立即回查权威库。
 * - 若未配置共享失效总线：每次判定直接回查权威库，确保停用事务提交后新请求零放行。
 * - 权威库不可用时 fail-closed（isExecutable 返回 false），绝不降级使用过期缓存放行。
 */
final class PluginRuntimeStatusService implements PluginRuntimeStatusInterface
{
    /** @var array<string, PluginRuntimeSnapshot> */
    private array $snapshots = [];

    /** @var array<string, int> */
    private array $cachedVersions = [];

    public function __construct(
        private readonly PluginStateStoreInterface $stateStore,
        private readonly ?PluginInvalidationBusInterface $invalidationBus = null,
    ) {
    }

    public function installedVersion(string $pluginCode): ?string
    {
        $snapshot = $this->resolveSnapshot($pluginCode);

        return $snapshot?->installedVersion();
    }

    public function enabledVersion(string $pluginCode): ?string
    {
        $snapshot = $this->resolveSnapshot($pluginCode);

        return $snapshot?->enabledVersion();
    }

    public function isExecutable(string $pluginCode): bool
    {
        if (!self::isValidCode($pluginCode)) {
            return false;
        }
        $snapshot = $this->resolveSnapshot($pluginCode);

        return $snapshot instanceof PluginRuntimeSnapshot && $snapshot->isExecutable();
    }

    public function stateVersion(string $pluginCode): int
    {
        $snapshot = $this->resolveSnapshot($pluginCode);

        return $snapshot instanceof PluginRuntimeSnapshot ? $snapshot->stateVersion : 0;
    }

    public function globalStateVersion(): int
    {
        if ($this->invalidationBus instanceof PluginInvalidationBusInterface) {
            try {
                $busVersion = $this->invalidationBus->globalVersion();
                if ($busVersion !== null) {
                    return $busVersion;
                }
            } catch (\Throwable) {
                // 共享总线故障时回落权威库。
            }
        }
        try {
            return $this->stateStore->globalStateVersion();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** 权威判定当前插件执行资格；停用或异常直接抛出 403 PLUGIN_DISABLED。 */
    public function assertExecutable(string $pluginCode): PluginRuntimeSnapshot
    {
        if (!self::isValidCode($pluginCode)) {
            throw new PluginDisabledException($pluginCode);
        }
        $snapshot = $this->resolveSnapshot($pluginCode);
        if (!$snapshot instanceof PluginRuntimeSnapshot || !$snapshot->isExecutable()) {
            throw new PluginDisabledException($pluginCode);
        }

        return $snapshot;
    }

    /** 启停或生命周期事务提交后调用：立即失效本进程缓存并广播至全部 Worker。 */
    public function notifyStateChanged(string $pluginCode, int $stateVersion): void
    {
        unset($this->snapshots[$pluginCode], $this->cachedVersions[$pluginCode]);
        if ($this->invalidationBus instanceof PluginInvalidationBusInterface) {
            $this->invalidationBus->publishInvalidation($pluginCode, $stateVersion);
        }
    }

    /** 主动失效单个或全部本进程缓存（Worker 重载或测试复位用）。 */
    public function resetLocalCache(?string $pluginCode = null): void
    {
        if ($pluginCode === null) {
            $this->snapshots = [];
            $this->cachedVersions = [];

            return;
        }
        unset($this->snapshots[$pluginCode], $this->cachedVersions[$pluginCode]);
    }

    private function resolveSnapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        if (!self::isValidCode($pluginCode)) {
            return null;
        }
        $busVersion = $this->readBusVersion($pluginCode);
        if (
            $busVersion !== null
            && isset($this->snapshots[$pluginCode], $this->cachedVersions[$pluginCode])
            && $this->cachedVersions[$pluginCode] === $busVersion
        ) {
            return $this->snapshots[$pluginCode];
        }

        try {
            $fresh = $this->stateStore->snapshot($pluginCode);
        } catch (\Throwable) {
            // 权威库不可用时 fail-closed，同时清掉旧缓存防止后续误放行。
            unset($this->snapshots[$pluginCode], $this->cachedVersions[$pluginCode]);

            return null;
        }

        if (!$fresh instanceof PluginRuntimeSnapshot) {
            unset($this->snapshots[$pluginCode], $this->cachedVersions[$pluginCode]);

            return null;
        }

        if ($busVersion !== null) {
            $effectiveVersion = max($busVersion, $fresh->stateVersion);
            $this->snapshots[$pluginCode] = $fresh;
            $this->cachedVersions[$pluginCode] = $effectiveVersion;
        } else {
            unset($this->snapshots[$pluginCode], $this->cachedVersions[$pluginCode]);
        }

        return $fresh;
    }

    private function readBusVersion(string $pluginCode): ?int
    {
        if (!$this->invalidationBus instanceof PluginInvalidationBusInterface) {
            return null;
        }
        try {
            return $this->invalidationBus->currentVersion($pluginCode);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function isValidCode(string $pluginCode): bool
    {
        return preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) === 1;
    }
}
