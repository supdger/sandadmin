<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\Plugin;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\MemoryInvalidationBus;
use Sandadmin\Application\Plugin\PluginRuntimeStatusService;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginRuntimeSnapshot;
use Sandadmin\Domain\Plugin\PluginStateStoreInterface;

final class PluginRuntimeStatusServiceTest extends TestCase
{
    public function testDistinguishesInstalledEnabledAndExecutableStates(): void
    {
        $store = new MemoryStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.2.0', 3),
            'sand-iam' => new PluginRuntimeSnapshot('sand-iam', 'disabled', '1.0.0', 5),
            'sand-old' => new PluginRuntimeSnapshot('sand-old', 'uninstalled', '0.9.0', 2),
        ]);
        $service = new PluginRuntimeStatusService($store);

        self::assertSame('1.2.0', $service->installedVersion('sand-ai'));
        self::assertSame('1.2.0', $service->enabledVersion('sand-ai'));
        self::assertTrue($service->isExecutable('sand-ai'));
        self::assertSame(3, $service->stateVersion('sand-ai'));

        // 停用插件仍保留已安装版本，不被误判为已卸载，但无执行资格
        self::assertSame('1.0.0', $service->installedVersion('sand-iam'));
        self::assertNull($service->enabledVersion('sand-iam'));
        self::assertFalse($service->isExecutable('sand-iam'));
        self::assertSame(5, $service->stateVersion('sand-iam'));

        self::assertNull($service->installedVersion('sand-old'));
        self::assertNull($service->enabledVersion('sand-old'));
        self::assertFalse($service->isExecutable('sand-old'));
    }

    public function testMultiWorkerInvalidationBlocksNewRequestsImmediately(): void
    {
        $store = new MemoryStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.2.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);

        $workerAlpha = new PluginRuntimeStatusService($store, $bus);
        $workerBeta = new PluginRuntimeStatusService($store, $bus);

        self::assertTrue($workerAlpha->isExecutable('sand-ai'));
        self::assertTrue($workerBeta->isExecutable('sand-ai'));
        $readsBefore = $store->readCount();

        // 版本未变化时 Worker Beta 命中版本化缓存，不额外打库
        self::assertTrue($workerBeta->isExecutable('sand-ai'));
        self::assertSame($readsBefore, $store->readCount());

        // Worker Alpha 提交停用事务并发布失效事件：Worker Beta 下一次请求 0 延迟拒绝
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.2.0', 2));
        $workerAlpha->notifyStateChanged('sand-ai', 2);

        self::assertFalse($workerBeta->isExecutable('sand-ai'));
        self::assertNull($workerBeta->enabledVersion('sand-ai'));
        self::assertSame('1.2.0', $workerBeta->installedVersion('sand-ai'));

        $this->expectException(PluginDisabledException::class);
        $workerBeta->assertExecutable('sand-ai');
    }

    public function testStaleBusVersionCannotProveCachedSnapshotFresh(): void
    {
        $store = new MemoryStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.2.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);
        $workerBeta = new PluginRuntimeStatusService($store, $bus);
        self::assertTrue($workerBeta->isExecutable('sand-ai'));

        // 停用事务已提交但广播失败：共享总线仍停在 1，不能证明 Worker Beta 旧缓存新鲜。
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.2.0', 2));

        self::assertFalse($workerBeta->isExecutable('sand-ai'));
    }

    public function testFailsClosedWhenStoreOrBusIsUnavailable(): void
    {
        $store = new MemoryStateStore([
            'sand-ai' => new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.2.0', 1),
        ]);
        $bus = new MemoryInvalidationBus();
        $bus->publishInvalidation('sand-ai', 1);
        $service = new PluginRuntimeStatusService($store, $bus);

        self::assertTrue($service->isExecutable('sand-ai'));

        // 总线故障但权威库正常：回查权威库，停用仍立即生效
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'disabled', '1.2.0', 2));
        $bus->setUnavailable(true);
        self::assertFalse($service->isExecutable('sand-ai'));

        // 权威库也故障：fail-closed，绝不使用旧缓存放行
        $store->put(new PluginRuntimeSnapshot('sand-ai', 'enabled', '1.2.0', 3));
        $bus->setUnavailable(false);
        $bus->publishInvalidation('sand-ai', 3);
        self::assertTrue($service->isExecutable('sand-ai'));

        $bus->setUnavailable(true);
        $store->setBroken(true);
        self::assertFalse($service->isExecutable('sand-ai'));
    }
}

final class MemoryStateStore implements PluginStateStoreInterface
{
    /** @var array<string, PluginRuntimeSnapshot> */
    private array $rows;

    private int $reads = 0;

    private bool $broken = false;

    /** @param array<string, PluginRuntimeSnapshot> $rows */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function put(PluginRuntimeSnapshot $snapshot): void
    {
        $this->rows[$snapshot->code] = $snapshot;
    }

    public function setBroken(bool $broken): void
    {
        $this->broken = $broken;
    }

    public function readCount(): int
    {
        return $this->reads;
    }

    public function snapshot(string $pluginCode): ?PluginRuntimeSnapshot
    {
        if ($this->broken) {
            throw new \RuntimeException('authoritative plugin state store unavailable');
        }
        $this->reads++;

        return $this->rows[$pluginCode] ?? null;
    }

    public function globalStateVersion(): int
    {
        if ($this->broken) {
            throw new \RuntimeException('authoritative plugin state store unavailable');
        }
        $sum = 0;
        foreach ($this->rows as $row) {
            $sum += $row->stateVersion;
        }

        return $sum;
    }
}
