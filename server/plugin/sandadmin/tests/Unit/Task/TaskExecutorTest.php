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

    public function testTickFailsUnknownType(): void
    {
        $this->dispatcher->dispatch('missing.handler', [], 7);
        $done = $this->executor()->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Failed, $done->state);
        self::assertSame('unknown_type', $done->errorCode);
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
        self::assertSame(TaskState::Failed, $done->state);
        self::assertSame('handler_failed', $done->errorCode);
    }

    public function testNonPluginHandlerThrowingPluginDisabledFailsTerminally(): void
    {
        // 普通宿主处理器自己抛 PluginDisabledException 不构成执行前资格证明：
        // 处理器已经运行，必须按 handler_failed 终态，绝不释放回队列重放。
        $dispatched = $this->dispatcher->dispatch('plain.job', [], 7);
        $failed = $this->executor([
            'plain.job' => new class implements TaskHandler {
                public function handle(TaskRun $task, TaskProgress $progress): ?array
                {
                    throw new \Sandadmin\Domain\Plugin\PluginDisabledException('inventory');
                }
            },
        ])->tick();

        self::assertNotNull($failed);
        self::assertSame($dispatched->publicId, $failed->publicId);
        self::assertSame(TaskState::Failed, $failed->state, '已运行的处理器抛停用异常必须是终态失败');
        self::assertSame('handler_failed', $failed->errorCode);
        self::assertSame(1, $failed->attempt, '已进入处理器的失败不得回滚 attempt');
        self::assertNotNull($failed->finishTime, '终态失败必须写完成时间');
        // failed 是终态：不会被再次认领重放
        self::assertNull($this->executor([
            'plain.job' => new class implements TaskHandler {
                public function handle(TaskRun $task, TaskProgress $progress): array
                {
                    return ['ok' => true];
                }
            },
        ])->tick());
    }

    public function testPluginEligibilityRejectionReleasesClaimBackToQueue(): void
    {
        // 真实执行前资格拒绝：权威快照绑定的装配代次与本进程冻结代次不一致，
        // dispatchTask 在进处理器前抛出未包装的 PluginDisabledException，
        // 任务放回队列、attempt 回滚、租约清空，资格恢复后同一任务可跑完。
        $handler = new class implements \Sandadmin\Task\PluginTaskHandler {
            public bool $entered = false;

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                throw new \LogicException('插件任务必须经 handleForPlugin 注入身份执行');
            }

            public function handleForPlugin(
                TaskRun $task,
                TaskProgress $progress,
                \Sandadmin\Infra\Db\Connection\PluginConnectionIdentity $plugin,
            ): array {
                $this->entered = true;

                return ['ok' => true];
            }
        };
        $dispatched = $this->dispatcher->dispatch('plugin.job', [], 7);
        $released = $this->pluginExecutor($handler, 'stale-release-from-older-worker')->tick();

        self::assertNotNull($released);
        self::assertSame($dispatched->publicId, $released->publicId);
        self::assertSame(TaskState::Queued, $released->state, '执行前资格拒绝必须放回队列而不是写终态');
        self::assertSame(0, $released->attempt, '资格拒绝释放不得消耗重试次数');
        self::assertNull($released->lockedBy, '释放后租约必须清空，具备资格的 Worker 才能再认领');
        self::assertNull($released->errorCode, '释放不是失败：不得落 handler_failed 终态错误');
        self::assertNull($released->finishTime, '释放不是终态：不得写完成时间');
        self::assertFalse($handler->entered, '资格核验失败时处理器不得运行');

        // 权威账本重新发布到本进程代次后执行资格恢复，同一任务被再次认领并跑完。
        $done = $this->pluginExecutor($handler, null)->tick();
        self::assertNotNull($done);
        self::assertSame($dispatched->publicId, $done->publicId);
        self::assertSame(TaskState::Succeeded, $done->state);
        self::assertTrue($handler->entered);
    }

    public function testPluginHandlerThrowingDisabledAfterEntryFailsTerminally(): void
    {
        // 已进入处理器后抛 PluginDisabledException：边界包装证明「已运行」，
        // 按 handler_failed 终态，绝不释放回 queued、attempt 不回滚。
        $handler = new class implements \Sandadmin\Task\PluginTaskHandler {
            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                throw new \LogicException('插件任务必须经 handleForPlugin 注入身份执行');
            }

            public function handleForPlugin(
                TaskRun $task,
                TaskProgress $progress,
                \Sandadmin\Infra\Db\Connection\PluginConnectionIdentity $plugin,
            ): ?array {
                throw new \Sandadmin\Domain\Plugin\PluginDisabledException('inventory');
            }
        };
        $dispatched = $this->dispatcher->dispatch('plugin.job', [], 7);
        $failed = $this->pluginExecutor($handler, null)->tick();

        self::assertNotNull($failed);
        self::assertSame($dispatched->publicId, $failed->publicId);
        self::assertSame(TaskState::Failed, $failed->state, '已进入处理器后抛停用异常必须是终态失败');
        self::assertSame('handler_failed', $failed->errorCode);
        self::assertSame(1, $failed->attempt, '已进入处理器的失败不得回滚 attempt');
        self::assertNotNull($failed->finishTime);
    }

    public function testInPlaceCallbackUpgradeLeavesTaskForNewCliAssembly(): void
    {
        $file = sys_get_temp_dir() . '/sand-task-upgrade-' . bin2hex(random_bytes(6)) . '.php';
        $ledger = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
        $handlerFor = static fn (\Closure $callback) => new class($callback) implements \Sandadmin\Task\PluginTaskHandler {
            public bool $entered = false;

            /** @param \Closure(): string $callback */
            public function __construct(private readonly \Closure $callback)
            {
            }

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                throw new \LogicException('插件任务必须经 handleForPlugin 注入身份执行');
            }

            public function handleForPlugin(
                TaskRun $task,
                TaskProgress $progress,
                \Sandadmin\Infra\Db\Connection\PluginConnectionIdentity $plugin,
            ): array {
                $this->entered = true;

                return ['generation' => ($this->callback)()];
            }
        };
        try {
            file_put_contents($file, "<?php return static fn (): string => 'old';\n");
            $oldCallback = require $file;
            self::assertInstanceOf(\Closure::class, $oldCallback);
            $oldCatalog = new \Sandadmin\Application\Plugin\PluginExecutionCatalog(
                [],
                ['plugin.job' => 'inventory'],
                ['inventory.files' => ['plugin' => 'inventory', 'handler' => $oldCallback]],
            );
            $oldHandler = $handlerFor($oldCallback);
            $oldExecutor = $this->pluginExecutor($oldHandler, null, $oldCatalog, $ledger);

            file_put_contents($file, "<?php return static fn (): string => 'new';\n");
            $newCallback = require $file;
            self::assertInstanceOf(\Closure::class, $newCallback);
            $newCatalog = new \Sandadmin\Application\Plugin\PluginExecutionCatalog(
                [],
                ['plugin.job' => 'inventory'],
                ['inventory.files' => ['plugin' => 'inventory', 'handler' => $newCallback]],
            );
            $newHandler = $handlerFor($newCallback);
            $newExecutor = $this->pluginExecutor($newHandler, null, $newCatalog, $ledger);
            $ledger->enable('inventory', '1.0.0', $newCatalog->releaseId());
            $task = $this->dispatcher->dispatch('plugin.job', [], 7);

            $released = $oldExecutor->tick();
            self::assertNotNull($released);
            self::assertSame(TaskState::Queued, $released->state, '旧 CLI 装配必须把任务放回队列');
            self::assertSame(0, $released->attempt);
            self::assertNull($released->lockedBy);
            self::assertFalse($oldHandler->entered, '旧 CLI 装配不得进入旧回调');

            $done = $newExecutor->tick();
            self::assertNotNull($done);
            self::assertSame($task->publicId, $done->publicId);
            self::assertSame(TaskState::Succeeded, $done->state);
            self::assertSame(['generation' => 'new'], $done->result);
            self::assertTrue($newHandler->entered);
        } finally {
            @unlink($file);
        }
    }

    /**
     * 装配真实插件任务链路：冻结登记表/任务工厂进连接注册表，权威账本按给定
     * 装配代次启用 inventory；$releaseId 传 null 表示对齐本进程冻结代次。
     * 显式传入的共享账本由调用方发布代次，装配不得替调用方改写权威状态。
     */
    private function pluginExecutor(
        \Sandadmin\Task\PluginTaskHandler $handler,
        ?string $releaseId,
        ?\Sandadmin\Application\Plugin\PluginExecutionCatalog $catalog = null,
        ?\Sandadmin\Tests\Support\AuthoritativePluginLedger $ledger = null,
    ): TaskExecutor
    {
        $registry = \Sandadmin\Infra\Db\Connection\ConnectionRegistry::fromDatabaseConfig([
            'connections' => ['default' => ['write' => [
                'driver' => 'pgsql',
                'host' => 'db.example',
                'port' => 5432,
                'database' => 'host_write',
                'username' => 'appuser',
                'password' => 'pass',
            ]]],
            'connection_definitions' => [[
                'name' => 'default',
                'owner' => 'host',
                'owner_plugin' => null,
                'driver' => 'pdo_pgsql',
                'usage' => 'runtime_write',
                'runtime_config_key' => 'database.connections.default.write',
                'migration_config_key' => null,
                'migration_target_key' => 'pgsql://db.example:5432/host_write/public',
                'connections_per_process' => 1,
            ]],
        ]);
        $factory = new MappedTaskHandlerFactory(['plugin.job' => $handler], ['plugin.job' => 'inventory']);
        $catalog ??= new \Sandadmin\Application\Plugin\PluginExecutionCatalog([], ['plugin.job' => 'inventory']);
        // 与生产 TaskRuntime::fromRegistry 同一装配序列：登记表与任务工厂首次绑定即冻结。
        $bindAssembly = \Closure::bind(
            static function () use ($registry, $catalog, $factory): void {
                $registry->resolveExecutionCatalog($catalog);
                $registry->resolveTaskHandlerFactory($factory);
            },
            null,
            \Sandadmin\Task\TaskRuntime::class,
        );
        self::assertInstanceOf(\Closure::class, $bindAssembly);
        $bindAssembly();
        if ($ledger === null) {
            $ledger = new \Sandadmin\Tests\Support\AuthoritativePluginLedger();
            $ledger->enable('inventory', '1.0.0', $releaseId ?? $catalog->releaseId());
        }

        return new TaskExecutor(
            $this->store,
            $factory,
            $this->clock,
            'worker-test',
            TaskConfig::fromArray([
                'lease_seconds' => 60,
                'max_attempts' => 3,
                'timeout_seconds' => 300,
                'default_concurrency' => 4,
            ]),
            null,
            null,
            null,
            $registry,
            $ledger,
        );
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
        $done = $this->executor(['slow' => $handler], ['timeout_seconds' => 300])->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Failed, $done->state);
        self::assertSame('timeout', $done->errorCode);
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
        $done = $this->executor(['slow2' => $handler], ['timeout_seconds' => 300])->tick();
        self::assertNotNull($done);
        self::assertSame(TaskState::Failed, $done->state);
        self::assertSame('timeout', $done->errorCode);
    }

    public function testFailedTaskStaysTerminal(): void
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

        $done = $executor->tick();
        self::assertSame(TaskState::Failed, $done?->state);
        self::assertSame('handler_failed', $done->errorCode);
        // failed 是终态：不会被再次认领
        self::assertNull($executor->tick());
        self::assertSame(1, $done->attempt);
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
        $this->store->markSucceeded($first->publicId, 'w1', null, $this->clock->now());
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
        $this->store->reportProgress($claimed->publicId, 'w1', '处理中', 50, $this->clock->now(), 10);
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
        self::assertSame(TaskState::Failed, $done?->state);
        self::assertSame('invalid_result', $done->errorCode);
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
