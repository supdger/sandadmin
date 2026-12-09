<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\TestCase;
use Sandadmin\Task\InvalidTaskException;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\TaskConfig;
use Sandadmin\Task\TaskDispatcher;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskState;
use Sandadmin\Task\UnknownTaskTypeException;
use Sandadmin\Tests\Support\FakeTaskStore;
use Sandadmin\Tests\Support\FixedClock;
use Sandadmin\Tests\Support\TaskRunFixture;

final class TaskExecutorTest extends TestCase
{
    private FakeTaskStore $store;
    private FixedClock $clock;
    private TaskDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->store = new FakeTaskStore();
        $this->clock = new FixedClock();
        $this->dispatcher = new TaskDispatcher($this->store, $this->clock);
    }

    /**
     * @param array<string, TaskHandler> $handlers
     * @param array<string, mixed> $config
     */
    private function executor(array $handlers = [], array $config = []): TaskExecutor
    {
        $merged = $config + [
            'lease_seconds' => 60,
            'max_attempts' => 3,
            'timeout_seconds' => 300,
            'default_concurrency' => 4,
            'retry_jitter_basis_points' => 0,
        ];

        return new TaskExecutor(
            $this->store,
            new MappedTaskHandlerFactory($handlers + ['noop' => new \Sandadmin\Task\Handler\NoopTaskHandler()]),
            $this->clock,
            'worker-test',
            TaskConfig::fromArray($merged),
        );
    }

    public function testTickReturnsNullWhenEmpty(): void
    {
        self::assertNull($this->executor()->tick());
    }

    public function testTickRunsTaskToSucceeded(): void
    {
        $dispatched = $this->dispatcher->dispatch('noop', [], 7);
        $done = $this->executor()->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Succeeded, $done->state);
        self::assertSame(100, $done->progress);
        self::assertSame('已完成', $done->stage);
        self::assertSame(['ok' => true], $done->result);
        self::assertNotNull($done->startTime);
        self::assertNotNull($done->finishTime);
        self::assertSame(1, $done->attempt);
        self::assertSame('worker-test', $done->lockedBy);
        self::assertNull($this->executor()->tick());
        self::assertSame($dispatched->publicId, $done->publicId);
    }

    public function testIdempotentDispatchDoesNotRepeatExternalSideEffect(): void
    {
        $first = $this->dispatcher->dispatch('effect', [], 7, 'same-effect');
        $second = $this->dispatcher->dispatch('effect', [], 7, 'same-effect');
        self::assertSame($first->publicId, $second->publicId);
        $handler = new class implements TaskHandler {
            public int $count = 0;

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                $this->count++;

                return null;
            }
        };
        $executor = $this->executor(['effect' => $handler]);

        self::assertNotNull($executor->tick());
        self::assertNull($executor->tick());
        self::assertSame(1, $handler->count);
    }

    public function testTickFailsUnknownType(): void
    {
        $this->dispatcher->dispatch('missing.handler', [], 7);
        $done = $this->executor()->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Queued, $done->state);
        self::assertSame('unknown_type', $done->errorCode);
        self::assertNotNull($done->availableTime);
    }

    public function testTickFailsThrowingHandler(): void
    {
        $this->dispatcher->dispatch('boom', [], 7);
        $done = $this->executor([
            'boom' => new class implements TaskHandler {
                public function handle(TaskRun $task, TaskProgress $progress): ?array
                {
                    throw new \RuntimeException('boom');
                }
            },
        ])->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Queued, $done->state);
        self::assertSame('handler_failed', $done->errorCode);
        self::assertNotNull($done->availableTime);
    }

    public function testTickFailsOnTimeoutDuringProgress(): void
    {
        $this->dispatcher->dispatch('slow', [], 7);
        $handler = new class($this->clock) implements TaskHandler {
            public function __construct(private FixedClock $clock)
            {
            }

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                // 心跳前先把时钟推过超时上限：deadline 判定应在 report 内触发
                $this->clock->advance(400);
                $progress->report('仍在跑', 90);

                return null;
            }
        };
        $done = $this->executor(['slow' => $handler], ['timeout_seconds' => 300, 'lease_seconds' => 500])->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Queued, $done->state);
        self::assertSame('timeout', $done->errorCode);
        self::assertNotNull($done->availableTime);
    }

    public function testTickMarksTimeoutWhenHandlerOutlivesDeadline(): void
    {
        $this->dispatcher->dispatch('slow2', [], 7);
        $handler = new class($this->clock) implements TaskHandler {
            public function __construct(private FixedClock $clock)
            {
            }

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                $this->clock->advance(400);

                return null;
            }
        };
        $done = $this->executor(['slow2' => $handler], ['timeout_seconds' => 300, 'lease_seconds' => 500])->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Queued, $done->state);
        self::assertSame('timeout', $done->errorCode);
        self::assertNotNull($done->availableTime);
    }

    public function testFailedTaskRetriesThenEntersDeadLetterQueue(): void
    {
        $this->dispatcher->dispatch('boom', [], 7);
        $executor = $this->executor([
            'boom' => new class implements TaskHandler {
                public function handle(TaskRun $task, TaskProgress $progress): ?array
                {
                    throw new \RuntimeException('always');
                }
            },
        ], ['max_attempts' => 2]);

        $first = $executor->tick();
        self::assertSame(TaskState::Queued, $first?->state);
        self::assertSame(1, $first->attempt);
        self::assertSame('2026-11-10 00:00:05', $first->availableTime?->format('Y-m-d H:i:s'));
        // 未到退避点不能重领，防止失败风暴
        $blocked = $executor->tick();
        self::assertNull($blocked);

        $this->clock->advance(5);
        $second = $executor->tick();
        if (!$second instanceof TaskRun) {
            self::fail('第二次执行应返回任务');
        }
        self::assertSame(TaskState::Failed, $second->state);
        self::assertSame(2, $second->attempt);
        self::assertSame('handler_failed', $second->errorCode);
        self::assertNotNull($second->deadLetterTime);
        // 死信是终态：不会被再次认领
        $blocked = $executor->tick();
        self::assertNull($blocked);
    }

    public function testLeaseExpiryAllowsReclaim(): void
    {
        $this->dispatcher->dispatch('noop', [], 7);
        $config = TaskConfig::fromArray(['lease_seconds' => 10, 'max_attempts' => 3]);
        $executor = new TaskExecutor(
            $this->store,
            new MappedTaskHandlerFactory(['noop' => new \Sandadmin\Task\Handler\NoopTaskHandler()]),
            $this->clock,
            'worker-a',
            $config,
        );
        // 直接把任务置为 running 且租约已过期（模拟执行者崩溃）
        $claimed = $this->store->claimNext('worker-dead', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($claimed);
        $this->clock->advance(60);
        $reclaimed = $this->store->claimNext('worker-b', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($reclaimed);
        self::assertSame($claimed->publicId, $reclaimed->publicId);
        self::assertSame(2, $reclaimed->attempt);
        self::assertSame('worker-b', $reclaimed->lockedBy);
    }

    public function testMaxAttemptsFailsExhaustedTask(): void
    {
        $this->dispatcher->dispatch('noop', [], 7);
        $config = TaskConfig::fromArray(['lease_seconds' => 10, 'max_attempts' => 1]);
        $first = $this->store->claimNext('w1', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($first);
        self::assertSame(1, $first->attempt);
        // 租约过期后再次认领：attempt+1 > maxAttempts，应直接判失败
        $this->clock->advance(60);
        $second = $this->store->claimNext('w2', $this->clock->now(), $config->claimPolicy());
        self::assertNull($second);
        $task = $this->store->findByPublicId($first->publicId);
        self::assertSame(TaskState::Failed, $task?->state);
        self::assertSame('max_attempts_exceeded', $task->errorCode);
    }

    public function testConcurrencyLimitDefersExcessTasks(): void
    {
        $this->dispatcher->dispatch('noop', [], 7);
        $this->dispatcher->dispatch('noop', [], 7);
        $config = TaskConfig::fromArray(['default_concurrency' => 1, 'lease_seconds' => 60]);
        $first = $this->store->claimNext('w1', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($first);
        $second = $this->store->claimNext('w2', $this->clock->now(), $config->claimPolicy());
        self::assertNull($second);
        // 第一个完成后第二个可被认领
        self::assertNotNull($first->leaseToken);
        $this->store->markSucceeded($first->publicId, $first->leaseToken, null, $this->clock->now());
        $third = $this->store->claimNext('w2', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($third);
        self::assertNotSame($first->publicId, $third->publicId);
    }

    public function testPerTypeConcurrencyOverride(): void
    {
        $this->dispatcher->dispatch('slow.type', [], 7);
        $this->dispatcher->dispatch('fast.type', [], 7);
        $config = TaskConfig::fromArray([
            'default_concurrency' => 4,
            'concurrency' => ['slow.type' => 0],
            'lease_seconds' => 60,
        ]);
        $a = $this->store->claimNext('w1', $this->clock->now(), $config->claimPolicy());
        $b = $this->store->claimNext('w2', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNotSame($a->publicId, $b->publicId);
    }

    public function testProgressHeartbeatRenewsLease(): void
    {
        $this->dispatcher->dispatch('noop', [], 7);
        $config = TaskConfig::fromArray(['lease_seconds' => 10]);
        $claimed = $this->store->claimNext('w1', $this->clock->now(), $config->claimPolicy());
        self::assertNotNull($claimed);
        $this->clock->advance(8);
        self::assertNotNull($claimed->leaseToken);
        $this->store->reportProgress($claimed->publicId, $claimed->leaseToken, '处理中', 50, $this->clock->now(), 10);
        $task = $this->store->findByPublicId($claimed->publicId);
        self::assertSame(50, $task?->progress);
        self::assertSame('处理中', $task->stage);
        self::assertNotNull($task->leaseExpireTime);
        // 8+10=18 秒后才过期；此时推进 9 秒（距心跳 9 秒）仍未过期
        $this->clock->advance(9);
        $reclaim = $this->store->claimNext('w2', $this->clock->now(), $config->claimPolicy());
        self::assertNull($reclaim);
    }

    public function testResultSizeLimit(): void
    {
        $this->dispatcher->dispatch('big', [], 7);
        $handler = new class implements TaskHandler {
            /**
             * @return array<string, mixed>
             */
            public function handle(TaskRun $task, TaskProgress $progress): array
            {
                return ['blob' => str_repeat('x', 300000)];
            }
        };
        $done = $this->executor(['big' => $handler])->tick();
        self::assertSame(TaskState::Queued, $done?->state);
        self::assertSame('invalid_result', $done->errorCode);
        self::assertNotNull($done->availableTime);
    }

    public function testTickBindsRequestScopeDuringHandle(): void
    {
        $scope = new \Sandadmin\Infra\Log\RequestScope();
        $scope->clear();
        $handler = new class($scope) implements TaskHandler {
            public function __construct(private \Sandadmin\Infra\Log\RequestScope $scope)
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function handle(TaskRun $task, TaskProgress $progress): array
            {
                return ['fields' => $this->scope->fields()];
            }
        };
        $this->dispatcher->dispatch('noop', [], 7, null, 'req-trace0002', str_repeat('c', 32));

        $executor = $this->executorWithScope($handler, $scope);
        $done = $executor->tick();

        self::assertNotNull($done);
        $fields = $done->result['fields'] ?? [];
        self::assertIsArray($fields);
        self::assertSame('req-trace0002', $fields['request_id'] ?? null);
        self::assertSame(str_repeat('c', 32), $fields['trace_id'] ?? null);
        self::assertSame($done->publicId, $fields['task_id'] ?? null);
        self::assertSame(1, $fields['attempt'] ?? null);
        // 执行结束作用域必须清空，不串到下一任务
        self::assertSame([], $scope->fields());
        $scope->clear();
    }

    public function testTickIgnoresMalformedContextRequestId(): void
    {
        $scope = new \Sandadmin\Infra\Log\RequestScope();
        $scope->clear();
        $handler = new class($scope) implements TaskHandler {
            public function __construct(private \Sandadmin\Infra\Log\RequestScope $scope)
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function handle(TaskRun $task, TaskProgress $progress): array
            {
                return ['fields' => $this->scope->fields()];
            }
        };
        // 绕过 dispatcher 直接落库脏 __context（模拟手工改库），执行侧应忽略；
        // dispatcher 现在会剥掉调用方自带的 __context，脏值只能来自库内篡改
        $this->store->insert(TaskRunFixture::make(payload: ['__context' => ['request_id' => "bad\nid"]]));

        $done = $this->executorWithScope($handler, $scope)->tick();

        self::assertNotNull($done);
        $fields = $done->result['fields'] ?? [];
        self::assertIsArray($fields);
        self::assertArrayNotHasKey('request_id', $fields);
        self::assertSame([], $scope->fields());
        $scope->clear();
    }

    private function executorWithScope(TaskHandler $handler, \Sandadmin\Infra\Log\RequestScope $scope): TaskExecutor
    {
        return new TaskExecutor(
            $this->store,
            new MappedTaskHandlerFactory(['noop' => $handler]),
            $this->clock,
            'worker-test',
            TaskConfig::fromArray([
                'lease_seconds' => 60,
                'max_attempts' => 3,
                'timeout_seconds' => 300,
                'default_concurrency' => 4,
            ]),
            $scope,
        );
    }
}
