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
 * - 不使用时间 TTL 放行安全关键判定；进程内缓存只与权威库单行计数器读出的全局代次绑定。
 * - 每次判定先读权威全局代次；广播总线只作即时唤醒提示，不作为缓存新鲜证明。
 * - 权威代次缺失、倒退或读取异常时立即回查/拒绝，绝不降级使用过期缓存放行。
 * - 权威库不可用时 fail-closed（isExecutable 返回 false）。
 */
final class PluginRuntimeStatusService implements PluginRuntimeStatusInterface
{
    /** @var array<string, PluginRuntimeSnapshot> */
    private array $snapshots = [];

    /** @var array<string, int> 权威全局版本 => 缓存快照时的证明代次 */
    private array $cachedGlobalVersions = [];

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
        try {
            return $this->stateStore->globalStateVersion();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function runtimeSnapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        return $this->resolveSnapshot($pluginCode);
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
        unset($this->snapshots[$pluginCode], $this->cachedGlobalVersions[$pluginCode]);
        if ($this->invalidationBus instanceof PluginInvalidationBusInterface) {
            $this->invalidationBus->publishInvalidation($pluginCode, $stateVersion);
        }
    }

    /** 主动失效单个或全部本进程缓存（Worker 重载或测试复位用）。 */
    public function resetLocalCache(?string $pluginCode = null): void
    {
        if ($pluginCode === null) {
            $this->snapshots = [];
            $this->cachedGlobalVersions = [];

            return;
        }
        unset($this->snapshots[$pluginCode], $this->cachedGlobalVersions[$pluginCode]);
    }

    private function resolveSnapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        if (!self::isValidCode($pluginCode)) {
            return null;
        }

        try {
            $globalVersion = $this->stateStore->globalStateVersion();
        } catch (\Throwable) {
            // 无法证明缓存新鲜时立即清空并 fail-closed；权威库异常一律拒绝。
            $this->snapshots = [];
            $this->cachedGlobalVersions = [];

            return null;
        }
        if ($globalVersion <= 0) {
            // 旧式派生版本或空账本不能作为跨 Worker 单调代次证明，绝不命中进程内缓存。
            unset($this->snapshots[$pluginCode], $this->cachedGlobalVersions[$pluginCode]);
        } elseif (
            isset($this->snapshots[$pluginCode], $this->cachedGlobalVersions[$pluginCode])
            && $this->cachedGlobalVersions[$pluginCode] === $globalVersion
        ) {
            return $this->snapshots[$pluginCode];
        }

        try {
            $fresh = $this->stateStore->snapshot($pluginCode);
        } catch (\Throwable) {
            unset($this->snapshots[$pluginCode], $this->cachedGlobalVersions[$pluginCode]);

            return null;
        }

        if (!$fresh instanceof PluginRuntimeSnapshot) {
            unset($this->snapshots[$pluginCode], $this->cachedGlobalVersions[$pluginCode]);

            return null;
        }

        if ($globalVersion > 0) {
            $this->snapshots[$pluginCode] = $fresh;
            $this->cachedGlobalVersions[$pluginCode] = $globalVersion;
        }

        return $fresh;
    }

    private static function isValidCode(string $pluginCode): bool
    {
        return preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) === 1;
    }
}
