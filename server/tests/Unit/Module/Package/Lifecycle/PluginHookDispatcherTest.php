<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleHook;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecyclePhase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Module\Package\Lifecycle\PluginHookDispatcher;

/** 钩子分发：组织隔离、异常隔离、卸载后的内存引用清理。 */
final class PluginHookDispatcherTest extends TestCase
{
    public function testHookExceptionIsolatedAndLaterHookStillRuns(): void
    {
        $dispatcher = new PluginHookDispatcher();
        $failing = new RecordingLifecycleHook('boom');
        $recording = new RecordingLifecycleHook();
        $dispatcher->register('default', 'sand-hello', $failing);
        $dispatcher->register('default', 'sand-hello', $recording);

        $report = $dispatcher->dispatch($this->event('default'));

        self::assertFalse($report->ok());
        self::assertCount(1, $report->failures);
        self::assertSame(1, $failing->handleCount);
        self::assertSame(1, $recording->handleCount);
    }

    public function testHooksAreIsolatedByOrganization(): void
    {
        $dispatcher = new PluginHookDispatcher();
        $first = new RecordingLifecycleHook();
        $second = new RecordingLifecycleHook();
        $dispatcher->register('org-one', 'sand-hello', $first);
        $dispatcher->register('org-two', 'sand-hello', $second);

        $dispatcher->dispatch($this->event('org-one'));

        self::assertSame(1, $first->handleCount);
        self::assertSame(0, $second->handleCount);
    }

    public function testSameHookRegistrationIsIdempotent(): void
    {
        $dispatcher = new PluginHookDispatcher();
        $hook = new RecordingLifecycleHook();
        $dispatcher->register('default', 'sand-hello', $hook);
        $dispatcher->register('default', 'sand-hello', $hook);

        $dispatcher->dispatch($this->event('default'));

        self::assertSame(1, $hook->handleCount);
    }

    public function testRollbackExceptionIsolated(): void
    {
        $dispatcher = new PluginHookDispatcher();
        $failing = new RecordingLifecycleHook(null, 'rollback boom');
        $recording = new RecordingLifecycleHook();
        $dispatcher->register('default', 'sand-hello', $failing);
        $dispatcher->register('default', 'sand-hello', $recording);

        $report = $dispatcher->rollback($this->event('default'));

        self::assertFalse($report->ok());
        self::assertSame(1, $failing->rollbackCount);
        self::assertSame(1, $recording->rollbackCount);
    }

    public function testPurgePluginReleasesHookReference(): void
    {
        $dispatcher = new PluginHookDispatcher();
        $hook = new RecordingLifecycleHook();
        $reference = \WeakReference::create($hook);
        $dispatcher->register('default', 'sand-hello', $hook);

        $dispatcher->purgePlugin('default', 'sand-hello');
        unset($hook);
        gc_collect_cycles();

        self::assertNull($reference->get());
    }

    public function testPurgeOrgReleasesAllPluginHooks(): void
    {
        $dispatcher = new PluginHookDispatcher();
        $first = new RecordingLifecycleHook();
        $second = new RecordingLifecycleHook();
        $dispatcher->register('org-one', 'sand-hello', $first);
        $dispatcher->register('org-two', 'sand-hello', $second);

        $dispatcher->purgeOrg('org-one');
        $dispatcher->dispatch($this->event('org-one'));
        $dispatcher->dispatch($this->event('org-two'));

        self::assertSame(0, $first->handleCount);
        self::assertSame(1, $second->handleCount);
    }

    private function event(string $orgKey): PluginLifecycleEvent
    {
        return new PluginLifecycleEvent(
            $orgKey,
            'sand-hello',
            PluginLifecycleAction::Enable,
            PluginLifecyclePhase::Before,
            PluginLifecycleState::Installed,
            PluginLifecycleState::Enabled,
            '1.0.0',
            null,
        );
    }
}

final class RecordingLifecycleHook implements PluginLifecycleHook
{
    public int $handleCount = 0;
    public int $rollbackCount = 0;

    /** @var list<PluginLifecycleEvent> */
    public array $events = [];

    public function __construct(
        private readonly ?string $handleFailure = null,
        private readonly ?string $rollbackFailure = null,
    ) {
    }

    public function handle(PluginLifecycleEvent $event): void
    {
        $this->handleCount++;
        $this->events[] = $event;
        if ($this->handleFailure !== null) {
            throw new \RuntimeException($this->handleFailure);
        }
    }

    public function rollback(PluginLifecycleEvent $event): void
    {
        $this->rollbackCount++;
        if ($this->rollbackFailure !== null) {
            throw new \RuntimeException($this->rollbackFailure);
        }
    }
}
