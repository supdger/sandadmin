<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Task;

use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginStateWriter;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\DeferredPluginRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\PdoTaskStore;
use Sandadmin\Task\PluginTaskHandler;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskClaimPolicy;
use Sandadmin\Task\TaskConfig;
use Sandadmin\Task\TaskDispatcher;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskPage;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskRuntime;
use Sandadmin\Task\TaskState;
use Sandadmin\Task\TaskStore;
use Sandadmin\Tests\Integration\Support\PgTaskCase;
use Sandadmin\Tests\Support\DefaultAssembly;
use Sandadmin\Tests\Support\RecordingPluginTaskHandler;

/**
 * 插件任务执行资格的真实库回归：旧代次认领 SQL 闸、认领后失格竞态释放、
 * 已进入处理器后抛停用异常的终态语义。环境未提供 SAND_TEST_DB_URL 时整体跳过。
 */
final class PluginTaskEligibilityTest extends PgTaskCase
{
    private const PLUGIN = 'taskprobe';

    private const TYPE = 'plugin.taskprobe.sync';

    protected function tearDown(): void
    {
        if (self::$available) {
            self::pdo()->prepare('DELETE FROM sand_system_plugin WHERE code = ?')->execute([self::PLUGIN]);
            self::pdo()->exec('DELETE FROM sand_system_task_run');
        }
    }

    public function testStaleGenerationWorkerDoesNotClaimOrTouchTaskRows(): void
    {
        [$registry, $catalog, $factory] = $this->freezeAssembly(new RecordingPluginTaskHandler());
        $writer = new PluginStateWriter($registry->host());
        $previous = $writer->currentAssemblyRelease();
        $this->installPluginRow();

        try {
            $writer->publishAssemblyRelease($catalog->releaseId());
            $runtime = TaskRuntime::fromRegistry($registry, [], 'elig-stale-worker', $factory);
            $queued = $runtime->dispatcher->dispatch(self::TYPE, [], self::$userId);

            // 权威活动代次切到与本进程冻结代次不同的值：旧代次 Worker 在认领 SQL 里
            // 就领不到插件任务，任务行一行不动。
            $this->flipRelease('superseded-release-from-newer-worker');
            self::assertNull($runtime->executor->tick(), '旧代次 Worker 不得认领任何插件任务');
            $untouched = $runtime->store->findByPublicId($queued->publicId);
            self::assertNotNull($untouched);
            self::assertSame(TaskState::Queued, $untouched->state);
            self::assertSame(0, $untouched->attempt, '未认领的任务 attempt 不得变化');
            self::assertNull($untouched->lockedBy);
            self::assertNull($untouched->leaseExpireTime);

            // 权威活动代次切回本进程代次后，同一任务能被当前 Worker 认领并完成。
            $this->flipRelease($catalog->releaseId());
            $done = $runtime->executor->tick();
            self::assertNotNull($done);
            self::assertSame($queued->publicId, $done->publicId);
            self::assertSame(TaskState::Succeeded, $done->state, (string) $done->errorMessage);
            self::assertSame(['plugin' => self::PLUGIN], $done->result);
        } finally {
            $this->flipRelease($previous);
        }
    }

    public function testPostClaimEligibilityLossReleasesWithoutTerminalFailure(): void
    {
        [$registry, $catalog, $factory] = $this->freezeAssembly(new RecordingPluginTaskHandler());
        $writer = new PluginStateWriter($registry->host());
        $previous = $writer->currentAssemblyRelease();
        $this->installPluginRow();

        try {
            $writer->publishAssemblyRelease($catalog->releaseId());
            $inner = new PdoTaskStore(
                self::pdo(),
                $factory->pluginBindings(),
                $factory->hostTypes(),
                $catalog->releaseId(),
            );
            // 认领返回后、处理器执行前把插件停用：模拟资格核验竞态窗口。
            $store = new HookedTaskStore($inner);
            $store->afterClaim = static function (?TaskRun $claimed) use ($writer): void {
                if (!$claimed instanceof TaskRun) {
                    return;
                }
                self::pdo()->exec("UPDATE sand_system_plugin SET state = 'disabled' WHERE code = '" . self::PLUGIN . "'");
                // 状态翻转必须经版本通道广播，进程内缓存证明随之失效，与生产停用同一口径。
                $writer->advanceState(self::PLUGIN);
            };
            $executor = $this->pluginExecutor($registry, $factory, $store, 'elig-race-worker');
            $queued = (new TaskDispatcher($store, new SystemClock()))->dispatch(self::TYPE, [], self::$userId);

            $released = $executor->tick();
            self::assertNotNull($released);
            self::assertSame($queued->publicId, $released->publicId);
            self::assertSame(TaskState::Queued, $released->state, '执行前资格拒绝必须放回队列，不得写 handler_failed');
            self::assertSame(0, $released->attempt, '资格拒绝释放必须回滚 attempt');
            self::assertNull($released->lockedBy, '释放后租约必须清空');
            self::assertNull($released->leaseExpireTime);
            self::assertNull($released->errorCode);
            self::assertNull($released->finishTime);

            // 恢复执行资格后同一任务可被认领并完成。
            $store->afterClaim = null;
            self::pdo()->exec("UPDATE sand_system_plugin SET state = 'enabled' WHERE code = '" . self::PLUGIN . "'");
            $writer->advanceState(self::PLUGIN);
            $done = $executor->tick();
            self::assertNotNull($done);
            self::assertSame($queued->publicId, $done->publicId);
            self::assertSame(TaskState::Succeeded, $done->state, (string) $done->errorMessage);
        } finally {
            $this->flipRelease($previous);
        }
    }

    public function testHandlerThrownDisabledAfterEntryFailsTerminally(): void
    {
        $handler = new class implements PluginTaskHandler {
            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                throw new \LogicException('插件任务必须经 handleForPlugin 注入身份执行');
            }

            public function handleForPlugin(TaskRun $task, TaskProgress $progress, PluginConnectionIdentity $plugin): ?array
            {
                throw new \Sandadmin\Domain\Plugin\PluginDisabledException('taskprobe');
            }
        };
        [$registry, $catalog, $factory] = $this->freezeAssembly($handler);
        $writer = new PluginStateWriter($registry->host());
        $previous = $writer->currentAssemblyRelease();
        $this->installPluginRow();

        try {
            $writer->publishAssemblyRelease($catalog->releaseId());
            $store = new PdoTaskStore(
                self::pdo(),
                $factory->pluginBindings(),
                $factory->hostTypes(),
                $catalog->releaseId(),
            );
            $executor = $this->pluginExecutor($registry, $factory, $store, 'elig-terminal-worker');
            $queued = (new TaskDispatcher($store, new SystemClock()))->dispatch(self::TYPE, [], self::$userId);

            $failed = $executor->tick();
            self::assertNotNull($failed);
            self::assertSame($queued->publicId, $failed->publicId);
            self::assertSame(TaskState::Failed, $failed->state, '已进入处理器后抛停用异常必须是终态失败');
            self::assertSame('handler_failed', $failed->errorCode);
            self::assertSame(1, $failed->attempt, '已进入处理器的失败不得回滚 attempt');
            self::assertNotNull($failed->finishTime);
            self::assertNull($executor->tick(), 'failed 是终态：不得被再次认领重放');
        } finally {
            $this->flipRelease($previous);
        }
    }

    /**
     * 与生产 TaskRuntime::fromRegistry 同一装配序列：登记表与任务工厂首次绑定即冻结，
     * 插件任务类型与本测试插件主体显式绑定。
     *
     * @return array{ConnectionRegistry, PluginExecutionCatalog, MappedTaskHandlerFactory}
     */
    private function freezeAssembly(PluginTaskHandler $handler): array
    {
        $registry = DefaultAssembly::registry((string) getenv('SAND_TEST_DB_URL'));
        $catalog = new PluginExecutionCatalog([], [self::TYPE => self::PLUGIN]);
        $factory = new MappedTaskHandlerFactory([self::TYPE => $handler], [self::TYPE => self::PLUGIN]);
        $bind = \Closure::bind(
            static function () use ($registry, $catalog, $factory): void {
                $registry->resolveExecutionCatalog($catalog);
                $registry->resolveTaskHandlerFactory($factory);
            },
            null,
            TaskRuntime::class,
        );
        self::assertInstanceOf(\Closure::class, $bind);
        $bind();

        return [$registry, $catalog, $factory];
    }

    private function pluginExecutor(
        ConnectionRegistry $registry,
        MappedTaskHandlerFactory $factory,
        TaskStore $store,
        string $workerId,
    ): TaskExecutor {
        return new TaskExecutor(
            $store,
            $factory,
            new SystemClock(),
            $workerId,
            TaskConfig::fromArray([
                'lease_seconds' => 60,
                'max_attempts' => 3,
                'timeout_seconds' => 300,
                'default_concurrency' => 4,
            ]),
            null,
            null,
            $registry,
            $registry,
            new DeferredPluginRegistry($registry),
        );
    }

    private function installPluginRow(): void
    {
        self::pdo()->prepare('DELETE FROM sand_system_plugin WHERE code = ?')->execute([self::PLUGIN]);
        self::pdo()->prepare(
            'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
        )->execute([self::PLUGIN, 'task probe', '1.0.0', '^1.0', str_repeat('b', 64), 'enabled']);
    }

    /** 直接改写权威活动装配指针；发布/恢复之外的代次翻转只属于测试织入。 */
    private function flipRelease(string $release): void
    {
        try {
            self::pdo()->prepare('UPDATE sand_system_plugin_runtime_state SET assembly_release_id = ? WHERE id = 1')
                ->execute([$release]);
        } catch (\PDOException) {
            // 老库缺运行态指针表时代次闸整体不生效，本测试的断言会如实失败。
        }
    }
}

/** @internal 集成测试用：认领返回后执行竞态钩子，其余方法原样委托内层存储。 */
final class HookedTaskStore implements TaskStore
{
    /** @var null|\Closure(?TaskRun): void */
    public ?\Closure $afterClaim = null;

    public function __construct(private readonly TaskStore $inner)
    {
    }

    public function insert(TaskRun $task): void
    {
        $this->inner->insert($task);
    }

    public function findByPublicId(string $publicId): ?TaskRun
    {
        return $this->inner->findByPublicId($publicId);
    }

    public function findByIdempotencyKey(string $type, string $idempotencyKey): ?TaskRun
    {
        return $this->inner->findByIdempotencyKey($type, $idempotencyKey);
    }

    public function claimNext(string $workerId, \DateTimeImmutable $now, TaskClaimPolicy $policy): ?TaskRun
    {
        $claimed = $this->inner->claimNext($workerId, $now, $policy);
        $hook = $this->afterClaim;
        if ($hook instanceof \Closure) {
            $hook($claimed);
        }

        return $claimed;
    }

    public function reportProgress(
        string $publicId,
        string $workerId,
        string $stage,
        int $progress,
        \DateTimeImmutable $now,
        int $leaseSeconds,
    ): void {
        $this->inner->reportProgress($publicId, $workerId, $stage, $progress, $now, $leaseSeconds);
    }

    public function markSucceeded(string $publicId, string $workerId, ?array $result, \DateTimeImmutable $now): void
    {
        $this->inner->markSucceeded($publicId, $workerId, $result, $now);
    }

    public function markFailed(
        string $publicId,
        string $workerId,
        string $errorCode,
        string $errorMessage,
        \DateTimeImmutable $now,
    ): void {
        $this->inner->markFailed($publicId, $workerId, $errorCode, $errorMessage, $now);
    }

    public function releaseClaim(string $publicId, string $workerId, \DateTimeImmutable $now): void
    {
        $this->inner->releaseClaim($publicId, $workerId, $now);
    }

    public function search(?int $createdBy, ?string $type, ?string $state, int $page, int $pageSize): TaskPage
    {
        return $this->inner->search($createdBy, $type, $state, $page, $pageSize);
    }
}
