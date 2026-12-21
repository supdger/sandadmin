<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * 生命周期执行权协调器：统一编排 L0→L1→L2→L3→L4 执行权与锁顺序。
 * 通过 MigrationGateInterface 与迁移锁协作；MySQL DDL 必须具备物理迁移锁与开放意图；
 * 租约失效后即便 DDL 已落库也严禁激活制品或提交成功状态。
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
     *
     * @throws LockUnavailable
     */
    public function begin(
        string $requestId,
        string $requestHash,
        string $source,
        string $actorRef,
    ): ExecutionGrant {
        $this->orderGuard->assertCanAcquire(LockLevel::L0Idempotency, $requestId);
        $ticket = $this->singleFlight->claim($requestId, $requestHash, $source, $actorRef);
        $this->orderGuard->enter(LockLevel::L0Idempotency, $requestId);
        $this->orderGuard->enter(LockLevel::L1SingleFlight, $requestId);

        try {
            $this->orderGuard->assertCanAcquire(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
            $lease = $this->leaseBackend->acquire($this->lifecycleResource, $this->policy->ttlMs);
            if (!$lease instanceof DatabaseLease) {
                throw new LockUnavailable('lease_busy', '生命周期执行租约已被其他执行器持有，不排队');
            }
            $this->singleFlight->bindFence($ticket, $lease->fenceToken());
            $this->orderGuard->enter(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
        } catch (\Throwable $error) {
            $this->orderGuard->leave(LockLevel::L1SingleFlight, $requestId);
            $this->orderGuard->leave(LockLevel::L0Idempotency, $requestId);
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
     * 过期执行器接管：必须通过四信号联合核验（旧会话、进程、迁移锁、发布记录），
     * 严禁仅凭心跳过期判定死亡；接管成功后获得严格递增的新 fence_token。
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

        $this->orderGuard->enter(LockLevel::L0Idempotency, $ticket->requestId);
        $this->orderGuard->enter(LockLevel::L1SingleFlight, $ticket->requestId);
        try {
            $this->orderGuard->assertCanAcquire(LockLevel::L2LifecycleLease, $this->lifecycleResource->key());
            $lease = $this->leaseBackend->acquire($this->lifecycleResource, $this->policy->ttlMs);
            if (!$lease instanceof DatabaseLease) {
                throw new LockUnavailable('lease_busy', '接管期间执行租约已被其他执行器抢占');
            }
            if ($lease->fenceToken() <= $probe->fenceToken) {
                $this->leaseBackend->release($lease);
                throw new LockUnavailable('stale_fence', '接管获得的 fence_token 未严格递增，拒绝继续');
            }
            $this->singleFlight->bindFence($ticket, $lease->fenceToken());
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
     * 明确边界：MySQL DDL 绝不把数据库租约当事务替代品，必须同时具备物理迁移锁与已持久化开放意图。
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws LockUnavailable
     */
    public function runMigration(
        ExecutionGrant $grant,
        MigrationGateInterface $migrationGate,
        callable $operation,
        string $dialect = 'postgres',
        ?string $openIntentId = null,
    ): mixed {
        $lease = $grant->renewer->assertAlive();
        $this->leaseBackend->verify($lease);

        if ($dialect === 'mysql' && ($openIntentId === null || trim($openIntentId) === '')) {
            throw new LockUnavailable(
                'mysql_ddl_unprotected',
                '数据库租约不是 MySQL DDL 事务替代品：MySQL 迁移必须先登记开放迁移意图并配合固定物理会话迁移锁',
            );
        }

        $targetId = $migrationGate->targetIdentity();
        $this->orderGuard->enter(LockLevel::L3MigrationLock, $targetId);
        try {
            $migrationGate->acquire();
            $migrationGate->assertOwnership();
            $work = \Closure::fromCallable($operation);
            $result = $grant->renewer->runProtected(static function () use ($migrationGate, $work): mixed {
                $output = $work->__invoke();
                $migrationGate->assertOwnership();

                return $output;
            });
        } finally {
            try {
                $migrationGate->release();
            } finally {
                $this->orderGuard->leave(LockLevel::L3MigrationLock, $targetId);
            }
        }

        // DDL 完成后再次核验租约：若阻塞期间租约失效，严禁继续激活制品或写成功状态
        $afterLease = $grant->renewer->assertAlive();
        $this->leaseBackend->verify($afterLease);

        return $result;
    }

    /**
     * 首次安装引导例外：宿主空库时尚无生命周期表和锁表，
     * 允许在 bootstrapMode 下直接使用 L3 迁移锁完成基础建表。
     *
     * @template T
     * @param callable(): T $operation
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
            $result = $work->__invoke();
            $migrationGate->assertOwnership();

            return $result;
        } finally {
            try {
                $migrationGate->release();
            } finally {
                $this->orderGuard->leave(LockLevel::L3MigrationLock, $targetId);
            }
        }
    }

    /**
     * 同库业务事务内 fencing 核验（申请更新、插件状态更新、发布意图与同库审计）。
     *
     * @throws LockUnavailable
     */
    public function guardTransaction(ExecutionGrant $grant, Connection $transaction): void
    {
        $lease = $grant->renewer->assertAlive();
        $this->leaseBackend->guard($lease, $transaction);
    }

    /**
     * L4：释放 L3 迁移锁后，在有效 L2 租约保护下执行单一发布者版本条件切换。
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
        $lease = $grant->renewer->assertAlive();
        $this->leaseBackend->verify($lease);

        $this->orderGuard->enter(LockLevel::L4ReleaseSwitch, $targetReleaseId);
        try {
            $releaseLock->activate($lease, $candidateDir, $expectedReleaseId, $targetReleaseId);
        } finally {
            $this->orderGuard->leave(LockLevel::L4ReleaseSwitch, $targetReleaseId);
        }
    }

    /**
     * 核验执行权后提交最终状态并按逆序释放 L2/L1/L0。
     *
     * @throws LockUnavailable
     */
    public function complete(ExecutionGrant $grant, string $targetState): void
    {
        $lease = $grant->renewer->assertAlive();
        $this->leaseBackend->verify($lease);

        try {
            $this->singleFlight->settle($grant->ticket, $lease->fenceToken(), $targetState);
        } finally {
            $this->releaseGrant($grant);
        }
    }

    /** 异常或放弃路径：尽最大努力释放 L2 租约并按逆序退出锁层级。 */
    public function abort(ExecutionGrant $grant): void
    {
        $this->releaseGrant($grant);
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
