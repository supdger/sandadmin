<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\ResidentMemoryGuard;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\TaskConfig;
use Sandadmin\Task\TaskDispatcher;
use Sandadmin\Task\TaskEnvelope;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Support\ArrayContextStore;
use Sandadmin\Tests\Support\FakeTaskStore;
use Sandadmin\Tests\Support\FixedClock;

final class TaskQueueRetryTest extends TestCase
{
    private FakeTaskStore $store;

    private FixedClock $clock;

    private TaskDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->store = new FakeTaskStore();
        $this->clock = new FixedClock('2026-11-10 00:00:00');
        $this->dispatcher = new TaskDispatcher($this->store, $this->clock);
    }

    public function testDelayedEnvelopeWaitsUntilAvailableTime(): void
    {
        $this->dispatcher->dispatchEnvelope(TaskEnvelope::delayed(
            'noop',
            ['x' => 1],
            7,
            new \DateTimeImmutable('2026-11-10 00:01:00+00:00'),
        ));
        $executor = $this->executor(['noop' => $this->noopHandler()]);

        $blocked = $executor->tick();
        self::assertNull($blocked);
        $this->clock->advance(60);
        $done = $executor->tick();
        if (!$done instanceof TaskRun) {
            self::fail('延时任务到点后应执行');
        }
        self::assertSame(TaskState::Succeeded, $done->state);
    }

    public function testReleaseLeaseReturnsTaskWithoutWaitingForExpiry(): void
    {
        $task = $this->dispatcher->dispatch('noop', [], 7);
        $config = TaskConfig::fromArray(['lease_seconds' => 60, 'max_attempts' => 3]);
        $claimed = $this->store->claimNext('worker-a', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($claimed);

        self::assertNotNull($claimed->leaseToken);
        $this->store->releaseLease($task->publicId, $claimed->leaseToken, $this->clock->now());
        $reclaimed = $this->store->claimNext('worker-b', $this->clock->now(), $config->claimPolicy());

        self::assertNotNull($reclaimed);
        self::assertSame('worker-b', $reclaimed->lockedBy);
    }

    public function testDeadLetterSingleAndBatchReplay(): void
    {
        $first = $this->dispatcher->dispatch('boom', [], 7);
        $second = $this->dispatcher->dispatch('boom', [], 7);
        $executor = $this->executor(['boom' => new class implements TaskHandler {
            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                throw new \RuntimeException('always');
            }
        }], ['max_attempts' => 1]);
        $executor->tick();
        $executor->tick();

        self::assertSame(2, $this->store->searchDead(1, 10)->total);
        self::assertFalse($this->store->replayDead('missing', $this->clock->now()));
        self::assertTrue($this->store->replayDead($first->publicId, $this->clock->now()));
        self::assertSame(1, $this->store->searchDead(1, 10)->total);
        self::assertSame(1, $this->store->replayDeadMany([$second->publicId, $second->publicId, 'missing'], $this->clock->now()));
        self::assertSame(0, $this->store->searchDead(1, 10)->total);

        $replayed = $this->store->findByPublicId($first->publicId);
        self::assertSame(TaskState::Queued, $replayed?->state);
        self::assertSame(0, $replayed->attempt);
    }

    public function testContextResidueFailsTaskAndIsCleanedBeforeRetry(): void
    {
        $contexts = new ArrayContextStore();
        $this->dispatcher->dispatch('dirty', [], 7);
        $executor = $this->executor([
            'dirty' => new class($contexts) implements TaskHandler {
                public function __construct(private ArrayContextStore $contexts)
                {
                }

                public function handle(TaskRun $task, TaskProgress $progress): ?array
                {
                    $this->contexts->set('tenant', 9);

                    return null;
                }
            },
        ], [], $contexts);

        $done = $executor->tick();

        self::assertSame(TaskState::Queued, $done?->state);
        self::assertSame('resident_residue', $done->errorCode);
        self::assertSame([], $contexts->keys());
    }

    /**
     * @param array<string, TaskHandler> $handlers
     * @param array<string, mixed> $config
     */
    private function executor(array $handlers, array $config = [], ?ArrayContextStore $contexts = null): TaskExecutor
    {
        $merged = $config + [
            'lease_seconds' => 60,
            'max_attempts' => 3,
            'timeout_seconds' => 300,
            'default_concurrency' => 4,
            'retry_jitter_basis_points' => 0,
        ];
        $guard = $contexts === null ? null : new ResidentMemoryGuard(contexts: $contexts);

        return new TaskExecutor(
            $this->store,
            new MappedTaskHandlerFactory($handlers + ['noop' => $this->noopHandler()]),
            $this->clock,
            'worker-test',
            TaskConfig::fromArray($merged),
            null,
            null,
            $guard,
        );
    }

    private function noopHandler(): TaskHandler
    {
        return new class implements TaskHandler {
            public function handle(TaskRun $task, TaskProgress $progress): array
            {
                return ['ok' => true];
            }
        };
    }
}
