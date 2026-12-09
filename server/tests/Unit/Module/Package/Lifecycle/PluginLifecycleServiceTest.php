<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleHook;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleOperation;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecyclePhase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStateException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStore;
use Sandadmin\Infra\Plugin\Lifecycle\MemoryStateStore;
use Sandadmin\Module\Package\Lifecycle\PluginHookDispatcher;
use Sandadmin\Module\Package\Lifecycle\PluginLifecycleService;

/** 生命周期编排：严格状态转换、失败回滚、组织隔离与常驻内存钩子清理。 */
final class PluginLifecycleServiceTest extends TestCase
{
    public function testFullLifecycleTransitionsInOrder(): void
    {
        [$service, $store] = $this->service();
        $operation = new RecordingLifecycleOperation();

        $service->install('default', 'sand-hello', '1.0.0', $operation);
        self::assertSame(PluginLifecycleState::Installed, $service->record('default', 'sand-hello')->state);
        self::assertSame('1.0.0', $service->record('default', 'sand-hello')->version);

        $service->enable('default', 'sand-hello');
        self::assertSame(PluginLifecycleState::Enabled, $service->record('default', 'sand-hello')->state);

        $service->disable('default', 'sand-hello');
        self::assertSame(PluginLifecycleState::Disabled, $service->record('default', 'sand-hello')->state);

        $upgrade = new RecordingLifecycleOperation();
        $service->upgrade('default', 'sand-hello', '2.0.0', $upgrade);
        $record = $service->record('default', 'sand-hello');
        self::assertSame(PluginLifecycleState::Disabled, $record->state);
        self::assertSame('2.0.0', $record->version);
        self::assertNull($record->rollbackState);
        self::assertSame(1, $upgrade->runCount);

        $service->uninstall('default', 'sand-hello');
        $record = $service->record('default', 'sand-hello');
        self::assertSame(PluginLifecycleState::Uninstalled, $record->state);
        self::assertNull($record->version);
    }

    public function testIllegalStateJumpRejectedWithoutHooksOrOperation(): void
    {
        [$service, $store, $dispatcher] = $this->service();
        $hook = new ServiceRecordingHook();
        $operation = new RecordingLifecycleOperation();
        $dispatcher->register('default', 'sand-hello', $hook);

        try {
            $service->enable('default', 'sand-hello', $operation);
            self::fail('非法状态跳转没有被拒绝');
        } catch (PluginLifecycleStateException) {
            self::assertSame(0, $hook->handleCount);
            self::assertSame(0, $operation->runCount);
            self::assertSame(PluginLifecycleState::Uninstalled, $service->record('default', 'sand-hello')->state);
        }
        self::assertNull($store->find('default', 'sand-hello'));
    }

    public function testUpgradeFailureRestoresStateAndInvokesRollbackContract(): void
    {
        [$service, $store, $dispatcher] = $this->service();
        $hook = new ServiceRecordingHook();
        $dispatcher->register('default', 'sand-hello', $hook);
        $service->install('default', 'sand-hello', '1.0.0', new RecordingLifecycleOperation());
        $service->enable('default', 'sand-hello');
        $hook->handleCount = 0;

        $failing = new RecordingLifecycleOperation('upgrade exploded');
        try {
            $service->upgrade('default', 'sand-hello', '2.0.0', $failing);
            self::fail('升级失败没有抛出生命周期异常');
        } catch (PluginLifecycleException $error) {
            $record = $service->record('default', 'sand-hello');
            self::assertSame(PluginLifecycleState::Enabled, $record->state);
            self::assertSame('1.0.0', $record->version);
            self::assertSame(1, $failing->rollbackCount);
            self::assertSame(1, $hook->rollbackCount);
            self::assertStringContainsString('upgrade exploded', implode("\n", $error->problems()));
        }
    }

    public function testBeforeHookFailureBlocksMutationAndRunsHookRollback(): void
    {
        [$service, $store, $dispatcher] = $this->service();
        $hook = new ServiceRecordingHook(PluginLifecyclePhase::Before);
        $operation = new RecordingLifecycleOperation();
        $dispatcher->register('default', 'sand-hello', $hook);

        try {
            $service->install('default', 'sand-hello', '1.0.0', $operation);
            self::fail('前置钩子失败没有拒绝安装');
        } catch (PluginLifecycleException) {
            self::assertNull($store->find('default', 'sand-hello'));
            self::assertSame(0, $operation->runCount);
            self::assertSame(1, $hook->rollbackCount);
        }
    }

    public function testAfterHookFailureRestoresOriginalRecord(): void
    {
        [$service, $store, $dispatcher] = $this->service();
        $hook = new ServiceRecordingHook(PluginLifecyclePhase::After);
        $operation = new RecordingLifecycleOperation();
        $dispatcher->register('default', 'sand-hello', $hook);

        try {
            $service->install('default', 'sand-hello', '1.0.0', $operation);
            self::fail('后置钩子失败没有回滚安装');
        } catch (PluginLifecycleException) {
            self::assertNull($store->find('default', 'sand-hello'));
            self::assertSame(1, $operation->rollbackCount);
            self::assertSame(1, $hook->rollbackCount);
        }
    }

    public function testLifecycleRecordsAreIsolatedByOrganization(): void
    {
        [$service] = $this->service();

        $service->install('org-one', 'sand-hello', '1.0.0', new RecordingLifecycleOperation());

        self::assertSame(PluginLifecycleState::Installed, $service->record('org-one', 'sand-hello')->state);
        self::assertSame(PluginLifecycleState::Uninstalled, $service->record('org-two', 'sand-hello')->state);
    }

    public function testInterruptedUpgradeRollbackRestoresRecordedStableState(): void
    {
        [$service, $store, $dispatcher] = $this->service();
        $hook = new ServiceRecordingHook();
        $operation = new RecordingLifecycleOperation();
        $dispatcher->register('default', 'sand-hello', $hook);
        $store->save(new PluginLifecycleRecord(
            'default',
            'sand-hello',
            PluginLifecycleState::Upgrading,
            '1.0.0',
            '2.0.0',
            PluginLifecycleState::Enabled,
            '1.0.0',
        ));

        $service->rollbackUpgrade('default', 'sand-hello', $operation);

        $record = $service->record('default', 'sand-hello');
        self::assertSame(PluginLifecycleState::Enabled, $record->state);
        self::assertSame('1.0.0', $record->version);
        self::assertNull($record->rollbackState);
        self::assertSame(1, $operation->rollbackCount);
        self::assertSame(1, $hook->rollbackCount);
    }

    public function testRollbackUpgradeFromStableStateRejected(): void
    {
        [$service, $store] = $this->service();
        $store->save(new PluginLifecycleRecord('default', 'sand-hello', PluginLifecycleState::Enabled, '1.0.0'));

        $this->expectException(PluginLifecycleStateException::class);

        $service->rollbackUpgrade('default', 'sand-hello');
    }

    public function testStoreFailureBeforeOperationDoesNotInvokeOperationRollback(): void
    {
        $service = new PluginLifecycleService(new FailingSaveStore(), new PluginHookDispatcher());
        $operation = new RecordingLifecycleOperation();

        try {
            $service->install('default', 'sand-hello', '1.0.0', $operation);
            self::fail('账本写入失败没有抛出生命周期异常');
        } catch (PluginLifecycleException) {
            self::assertSame(0, $operation->runCount);
            self::assertSame(0, $operation->rollbackCount);
        }
    }

    public function testSameOrLowerUpgradeVersionRejected(): void
    {
        [$service] = $this->service();
        $service->install('default', 'sand-hello', '1.0.0', new RecordingLifecycleOperation());

        $this->expectException(PluginLifecycleException::class);

        $service->upgrade('default', 'sand-hello', '1.0.0', new RecordingLifecycleOperation());
    }

    /** @return array{0: PluginLifecycleService, 1: MemoryStateStore, 2: PluginHookDispatcher} */
    private function service(): array
    {
        $store = new MemoryStateStore();
        $dispatcher = new PluginHookDispatcher();

        return [new PluginLifecycleService($store, $dispatcher), $store, $dispatcher];
    }
}

final class RecordingLifecycleOperation implements PluginLifecycleOperation
{
    public int $runCount = 0;
    public int $rollbackCount = 0;

    public function __construct(private readonly ?string $failure = null)
    {
    }

    public function run(PluginLifecycleEvent $event): void
    {
        $this->runCount++;
        if ($this->failure !== null) {
            throw new \RuntimeException($this->failure);
        }
    }

    public function rollback(PluginLifecycleEvent $event, \Throwable $failure): void
    {
        $this->rollbackCount++;
    }

    public function commit(PluginLifecycleEvent $event): void
    {
    }
}

final class FailingSaveStore implements PluginLifecycleStore
{
    public function acquire(string $orgKey, string $app): void
    {
    }

    public function release(string $orgKey, string $app): void
    {
    }

    public function find(string $orgKey, string $app): ?PluginLifecycleRecord
    {
        return null;
    }

    /** @return list<PluginLifecycleRecord> */
    public function listByState(PluginLifecycleState $state): array
    {
        return [];
    }

    public function save(PluginLifecycleRecord $record): void
    {
        throw new \RuntimeException('store unavailable');
    }

    public function delete(string $orgKey, string $app): void
    {
    }
}

final class ServiceRecordingHook implements PluginLifecycleHook
{
    public int $handleCount = 0;
    public int $rollbackCount = 0;

    public function __construct(private readonly ?PluginLifecyclePhase $failurePhase = null)
    {
    }

    public function handle(PluginLifecycleEvent $event): void
    {
        $this->handleCount++;
        if ($event->phase === $this->failurePhase) {
            throw new \RuntimeException('hook failed at ' . $event->phase->value);
        }
    }

    public function rollback(PluginLifecycleEvent $event): void
    {
        $this->rollbackCount++;
    }
}
