<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * 生命周期执行权协调器：统一编排 L0→L1→L2→L3→L4 执行权与锁顺序。
 * 终态与发布切换不做“先独立验租、后提交”的 TOCTOU 检查；统一由租约保护事务
 * 在同一临界区内完成写前核验、业务条件写、提交前复核。
 */
final class LifecycleCoordinator
{
    private readonly LockResource $lifecycleResource;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     */
    public function __construct(
        private readonly LeaseBackendInterface $leaseBackend,
        private readonly LockRegistry $registry,
        private readonly SingleFlightGateInterface $singleFlight,
        private readonly LifecycleLeasePolicy $policy,
        private readonly ExecutorLiveness $liveness,
        private readonly LockOrderGuard $orderGuard,
        private readonly ?LeaseKeeperInterface $keeper = null,
        ?callable $monotonicClock = null,
    ) {
        $this->lifecycleResource = $this->registry->resource(LifecycleLeasePolicy::LIFECYCLE_RESOURCE);
        if (!$this->lifecycleResource->isDatabase()) {
            throw new LockUnavailable('cross_backend', 'host.plugin.lifecycle 必须登记为 database 后端');
        }
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
    }

    public function orderGuard(): LockOrderGuard
    {
        return $this->orderGuard;
    }

    public function policy(): LifecycleLeasePolicy
    {
        return $this->policy;
    }

    /**
     * L0 + L1 + L2：登记单飞申请并领取全局生命周期执行租约（不排队）。
     * 幂等命中只返回原申请凭证，绝不重复领取租约。
     *
     * @throws LockUnavailable
     */
    public function begin(
        string $requestId,
        string $requestHash,
        string $source,
        string $actorRef,
        string $kind = 'system_upgrade',
        string $targetCode = 'host',
        ?int $packageFileId = null,
    ): LifecycleClaim {
        $this->orderGuard->assertCanAcquire(LockLevel::L0Idempotency, $requestId);
        $ticket = $this->singleFlight->claim($requestId, $requestHash, $source, $actorRef, $kind, $targetCode, $packageFileId);
        $this->orderGuard->enter(LockLevel::L0Idempotency, $requestId);
        $this->orderGuard->enter(LockLevel::L1SingleFlight, $requestId);

        if ($ticket->idempotentHit) {
            $this->orderGuard->leave(LockLevel::L1SingleFlight, $requestId);
            $this->orderGuard->leave(LockLevel::L0Idempotency, $requestId);

            return LifecycleClaim::replay($ticket);
        }

        try {
            $this->orderGuard->assertCanAcquire(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
            $lease = $this->leaseBackend->acquireAtomically(
                $this->lifecycleResource,
                $this->policy->ttlMs,
                function (DatabaseLease $candidate, Connection $transaction) use ($ticket): void {
                    $this->singleFlight->bindFence($ticket, $candidate->fenceToken(), $candidate->ownerId(), $transaction);
                },
            );
            if (!$lease instanceof DatabaseLease) {
                throw new LockUnavailable('lease_busy', '生命周期执行租约已被其他执行器持有，不排队');
            }
            $this->orderGuard->enter(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
        } catch (\Throwable $error) {
            $compensationFailure = null;
            try {
                // 申请插入发生在租约授予事务之前；授予失败必须做条件补偿，
                // 但 commit_unknown 下若绑定实际已落库，条件删除会因 running/fence/executor 存在而拒绝误删。
                $this->singleFlight->discardUnboundClaim($ticket);
            } catch (\Throwable $failure) {
                $compensationFailure = $failure;
            }
            $this->orderGuard->leave(LockLevel::L1SingleFlight, $requestId);
            $this->orderGuard->leave(LockLevel::L0Idempotency, $requestId);
            if ($compensationFailure instanceof \Throwable) {
                throw new LockUnavailable(
                    'compensation_failed',
                    '租约授予失败且未绑定申请单补偿失败，已拒绝继续：' . $error->getMessage(),
                    $compensationFailure,
                );
            }
            throw $error;
        }

        $renewer = new LeaseRenewer(
            $this->leaseBackend,
            $lease,
            $this->policy,
            $this->keeper,
            $this->clock,
        );

        return LifecycleClaim::granted($ticket, new ExecutionGrant($ticket, $renewer));
    }

    /**
     * 恢复一张已持久化的 queued/running 申请：重新授予 L2 租约并把新的严格递增 fence
     * 原子绑回原申请。 crashed executor 留下的过期租约会按持久 executor/fence 核验后接管；
     * 正常步骤间已释放租约时则直接恢复。 repairTicket 可先在同一个授予事务内补齐旧行缺失的
     * request_hash/actor 列，修补与 fence 绑定同生共死，绝不先裸写后拿锁。
     *
     * @param callable(DatabaseLease, Connection): void|null $repairTicket
     * @throws LockUnavailable
     */
    public function resume(SingleFlightTicket $ticket, ?callable $repairTicket = null): ExecutionGrant
    {
        if (!in_array($ticket->state, ['queued', 'running'], true)) {
            throw new LockUnavailable('terminal_state', '已结案申请禁止恢复执行：' . $ticket->requestId);
        }
        $this->orderGuard->enter(LockLevel::L0Idempotency, $ticket->requestId);
        $this->orderGuard->enter(LockLevel::L1SingleFlight, $ticket->requestId);
        try {
            $this->orderGuard->assertCanAcquire(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
            $expectedOwner = $ticket->executorId !== null && $ticket->fenceToken !== null ? $ticket->executorId : null;
            $expectedFence = $expectedOwner !== null ? $ticket->fenceToken : null;
            $repair = $repairTicket === null ? null : \Closure::fromCallable($repairTicket);
            $lease = $this->leaseBackend->acquireAtomically(
                $this->lifecycleResource,
                $this->policy->ttlMs,
                function (DatabaseLease $candidate, Connection $transaction) use ($ticket, $repair): void {
                    if ($repair instanceof \Closure) {
                        $repair->__invoke($candidate, $transaction);
                    }
                    $this->singleFlight->bindFence($ticket, $candidate->fenceToken(), $candidate->ownerId(), $transaction);
                },
                $expectedOwner,
                $expectedFence,
            );
            if (!$lease instanceof DatabaseLease) {
                throw new LockUnavailable('lease_busy', '生命周期执行租约仍由其他执行器持有，不排队');
            }
            $this->orderGuard->enter(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
        } catch (\Throwable $error) {
            $this->orderGuard->leave(LockLevel::L1SingleFlight, $ticket->requestId);
            $this->orderGuard->leave(LockLevel::L0Idempotency, $ticket->requestId);
            throw $error;
        }

        $renewer = new LeaseRenewer(
            $this->leaseBackend,
            $lease,
            $this->policy,
            $this->keeper,
            $this->clock,
        );

        return new ExecutionGrant($ticket, $renewer);
    }

    /**
     * 过期执行器接管：四信号核验后，按旧 owner、原申请与 fence 在同一授予事务内原子认领；
     * 绑定失败会随事务整体回滚，绝不在本地退守卫后留下裸租约。
     *
     * @throws LockUnavailable
     */
    public function takeover(SingleFlightTicket $ticket, ExecutorProbe $probe): ExecutionGrant
    {
        $verdict = $this->liveness->evaluateTakeover($probe, $this->policy);
        if (!$verdict->canTakeover()) {
            $reason = $verdict->requiresManualRecovery() ? 'manual_recovery_required' : 'takeover_denied';
            throw new LockUnavailable(
                $reason,
                '拒绝接管旧执行器（' . implode(',', $verdict->reasons) . '）',
            );
        }
        $active = $this->singleFlight->activeTicket();
        if (!$active instanceof SingleFlightTicket || $active->requestId !== $ticket->requestId) {
            throw new LockUnavailable('takeover_conflict', '接管目标不是当前持久活动申请，拒绝接管');
        }

        $this->orderGuard->enter(LockLevel::L0Idempotency, $ticket->requestId);
        $this->orderGuard->enter(LockLevel::L1SingleFlight, $ticket->requestId);
        try {
            $this->orderGuard->assertCanAcquire(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
            $lease = $this->leaseBackend->acquireAtomically(
                $this->lifecycleResource,
                $this->policy->ttlMs,
                function (DatabaseLease $candidate, Connection $transaction) use ($ticket, $probe): void {
                    if ($candidate->fenceToken() <= $probe->fenceToken) {
                        throw new LockUnavailable('stale_fence', '接管获得的 fence_token 未严格递增，拒绝继续');
                    }
                    $this->singleFlight->bindFence($ticket, $candidate->fenceToken(), $candidate->ownerId(), $transaction);
                },
                $probe->ownerId,
                $probe->fenceToken,
            );
            if (!$lease instanceof DatabaseLease) {
                throw new LockUnavailable('lease_busy', '接管期间执行租约已被其他执行器抢占');
            }
            $this->orderGuard->enter(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
        } catch (\Throwable $error) {
            $this->orderGuard->leave(LockLevel::L1SingleFlight, $ticket->requestId);
            $this->orderGuard->leave(LockLevel::L0Idempotency, $ticket->requestId);
            throw $error;
        }

        $renewer = new LeaseRenewer(
            $this->leaseBackend,
            $lease,
            $this->policy,
            $this->keeper,
            $this->clock,
        );

        return new ExecutionGrant($ticket, $renewer);
    }

    /**
     * L3：在持有 L2 租约的前提下获取目标库迁移锁并执行迁移。
     * 方言只从迁移锁固定物理会话读取；取得 L3 后先从主库复核 L2 与持久开放意图，
     * DDL 返回后再次复核。MySQL 隐式提交不能把失效授权伪装成持续有效。
     *
     * @template T
     * @param callable(Connection): T $operation 回调收到的连接就是持有 L3 锁的固定物理连接
     * @return T
     * @throws LockUnavailable
     */
    public function runMigration(
        ExecutionGrant $grant,
        MigrationGateInterface $migrationGate,
        callable $operation,
    ): mixed {
        $grant->renewer->assertAlive();
        $dialect = $migrationGate->dialect();
        $targetId = $migrationGate->targetIdentity();
        $this->orderGuard->enter(LockLevel::L3MigrationLock, $targetId);
        try {
            $migrationGate->acquire();
            $migrationGate->assertOwnership();
            $this->assertOpenIntent($grant, 'L3 获取后（' . $dialect->value . '）');

            $work = \Closure::fromCallable($operation);
            $result = $grant->renewer->runProtected(
                static fn (): mixed => $migrationGate->executeOnLockedConnection($work),
            );

            $this->assertOpenIntent($grant, 'DDL 返回后（' . $dialect->value . '）');

            return $result;
        } catch (LockUnavailable $error) {
            $this->markFenceLoss($grant, $error);
            throw $error;
        } finally {
            try {
                $migrationGate->release();
            } finally {
                $this->orderGuard->leave(LockLevel::L3MigrationLock, $targetId);
            }
        }
    }

    /**
     * 首次安装引导例外：宿主空库时尚无生命周期表和锁表，
     * 允许在 bootstrapMode 下直接使用 L3 迁移锁完成基础建表。
     *
     * @template T
     * @param callable(Connection): T $operation 回调收到的连接就是持有 L3 锁的固定物理连接
     * @return T
     * @throws LockUnavailable
     */
    public function runBootstrapMigration(MigrationGateInterface $migrationGate, callable $operation): mixed
    {
        if (!$this->orderGuard->isBootstrapMode()) {
            throw new LockUnavailable(
                'bootstrap_only',
                '非首次安装引导模式禁止绕过 L2 生命周期租约直接执行迁移',
            );
        }
        $targetId = $migrationGate->targetIdentity();
        $this->orderGuard->enter(LockLevel::L3MigrationLock, $targetId);
        try {
            $migrationGate->acquire();
            $migrationGate->assertOwnership();
            $work = \Closure::fromCallable($operation);

            return $migrationGate->executeOnLockedConnection($work);
        } finally {
            try {
                $migrationGate->release();
            } finally {
                $this->orderGuard->leave(LockLevel::L3MigrationLock, $targetId);
            }
        }
    }

    /**
     * 同库业务写事务：进入事务先锁租约行核验，业务写后、提交前再核验；
     * 失权即整体回滚并抛明确 LockUnavailable。
     *
     * @template T
     * @param callable(Connection): T $write
     * @return T
     * @throws LockUnavailable
     */
    public function runGuardedTransaction(ExecutionGrant $grant, callable $write): mixed
    {
        $lease = $grant->renewer->assertAlive();

        return $this->leaseBackend->runInTransaction($lease, $write);
    }

    /**
     * L4：释放 L3 迁移锁后，在有效 L2 租约保护下执行单一发布者版本条件切换。
     * ReleaseSwitchLock 自己持有发布临界区，协作者不做先验后放再切。
     *
     * @throws LockUnavailable
     */
    public function activateRelease(
        ExecutionGrant $grant,
        ReleaseSwitchLock $releaseLock,
        string $candidateDir,
        ?string $expectedReleaseId,
        string $targetReleaseId,
    ): void {
        $grant->renewer->assertAlive();

        $this->orderGuard->enter(LockLevel::L4ReleaseSwitch, $targetReleaseId);
        try {
            $releaseLock->activate($grant->lease(), $candidateDir, $expectedReleaseId, $targetReleaseId);
        } catch (LockUnavailable $error) {
            $this->markFenceLoss($grant, $error);
            throw $error;
        } finally {
            $this->orderGuard->leave(LockLevel::L4ReleaseSwitch, $targetReleaseId);
        }
    }

    /**
     * 在租约保护事务内提交最终状态并按逆序释放 L2/L1/L0。
     * beforeSettle 可写入业务账本/发布指针；它与单飞终态处于同一事务，
     * 任一步失败整体回滚，禁止账本已改而申请仍 running 的裂口。
     *
     * @param callable(Connection): void|null $beforeSettle
     * @throws LockUnavailable
     */
    public function complete(ExecutionGrant $grant, string $targetState, ?callable $beforeSettle = null): void
    {
        $lease = $grant->renewer->assertAlive();

        try {
            $this->leaseBackend->runInTransaction(
                $lease,
                function (Connection $transaction) use ($grant, $lease, $targetState, $beforeSettle): void {
                    if ($beforeSettle !== null) {
                        $write = \Closure::fromCallable($beforeSettle);
                        $write->__invoke($transaction);
                    }
                    $this->singleFlight->settle($grant->ticket, $lease->fenceToken(), $targetState, $transaction);
                },
            );
        } catch (LockUnavailable $error) {
            $this->markFenceLoss($grant, $error);
            throw $error;
        } finally {
            $this->releaseGrant($grant);
        }
    }

    /** 异常或放弃路径：尽最大努力释放 L2 租约并按逆序退出锁层级。 */
    public function abort(ExecutionGrant $grant): void
    {
        $this->releaseGrant($grant);
    }

    /** 在租约行锁持有期间复核开放迁移意图；供 L3 前后 fail-closed 使用。 */
    private function assertOpenIntent(ExecutionGrant $grant, string $phase): void
    {
        $lease = $grant->renewer->assertAlive();
        try {
            $this->leaseBackend->runInTransaction(
                $lease,
                function (Connection $transaction) use ($grant, $lease): void {
                    $this->singleFlight->assertOpenIntent($grant->ticket, $lease->fenceToken(), $transaction);
                },
            );
        } catch (LockUnavailable $error) {
            throw new LockUnavailable($error->reason(), $phase . '：' . $error->getMessage(), $error);
        }
    }

    private function markFenceLoss(ExecutionGrant $grant, LockUnavailable $error): void
    {
        if (in_array($error->reason(), ['expired', 'fence_mismatch', 'session_mismatch', 'stale_fence'], true)) {
            $grant->renewer->markLost($error->reason());
        }
    }

    private function releaseGrant(ExecutionGrant $grant): void
    {
        try {
            $this->leaseBackend->release($grant->lease());
        } finally {
            $this->orderGuard->leave(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
            $this->orderGuard->leave(LockLevel::L1SingleFlight, $grant->ticket->requestId);
            $this->orderGuard->leave(LockLevel::L0Idempotency, $grant->ticket->requestId);
        }
    }
}
