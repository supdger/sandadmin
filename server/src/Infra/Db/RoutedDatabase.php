<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Closure;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Health\DatabaseMetrics;

/**
 * 逻辑连接路由器。写、事务、授权和一致读固定写主；只有显式普通 SELECT、
 * 主体标记已到期且副本连续健康时才走副本。
 */
final class RoutedDatabase
{
    /** @var Closure(): Connection */
    private readonly Closure $primaryFactory;

    /** @var (Closure(): Connection)|null */
    private readonly ?Closure $replicaFactory;

    /** @var Closure(): ReplicaSample */
    private readonly Closure $sampleProvider;

    private ?ReplicaSample $lastSample = null;

    private float $lastSampleAt = 0.0;

    /**
     * @param callable(): Connection $primaryFactory
     * @param callable(): Connection|null $replicaFactory
     * @param callable(): ReplicaSample|null $sampleProvider
     */
    public function __construct(
        private readonly ConnectionDefinition $definition,
        callable $primaryFactory,
        ?callable $replicaFactory,
        private readonly ?WriteStickiness $stickiness,
        private readonly ReplicaHeartbeat $heartbeat,
        private readonly ReplicaSelector $selector,
        private readonly DatabaseMetrics $metrics,
        ?callable $sampleProvider = null,
    ) {
        $this->primaryFactory = Closure::fromCallable($primaryFactory);
        $this->replicaFactory = $replicaFactory === null ? null : Closure::fromCallable($replicaFactory);
        $this->sampleProvider = $sampleProvider === null
            ? function (): ReplicaSample {
                if ($this->replicaFactory === null) {
                    return ReplicaSample::unavailable(self::monotonicTime());
                }

                return ReplicaHeartbeatWorker::sample($this->primaryConnection(), $this->replicaConnection(), $this->definition);
            }
            : Closure::fromCallable($sampleProvider);
    }

    /**
     * @template T
     * @param callable(ReplicaReader): T $select
     * @return T
     */
    public function read(DatabaseUse $use, callable $select): mixed
    {
        $use->assertOpen();
        if (!$this->canUseReplica($use)) {
            return $this->readPrimary($use, $select, 'pinned_or_unhealthy', true);
        }

        try {
            $connection = $this->replicaConnection();
            if ($use->noteConnection($this->definition->logicalName . ':replica')) {
                $this->deferConnectionCleanup($use, $connection, 'replica');
            }
            $this->metrics->noteReadRoute($this->definition->logicalName, 'replica', 'eligible', 'select');
            return Closure::fromCallable($select)->__invoke(new ReplicaReader($connection, $this->definition->logicalName, 'replica', $this->metrics));
        } catch (\Throwable $error) {
            if (!DatabaseFailure::isConnectionFailure($error)) {
                throw $error;
            }
            $this->metrics->noteConnectionFailure($this->definition->logicalName, 'replica', 'connect');
            $this->heartbeat->observe(ReplicaSample::unavailable(self::monotonicTime()), $this->definition->maxLagSeconds);

            return $this->readPrimary($use, $select, 'replica_failure', false);
        }
    }

    /**
     * 一致读固定主库，不消费副本资格。
     * @template T
     * @param callable(ReplicaReader): T $select
     * @return T
     */
    public function consistent(DatabaseUse $use, callable $select): mixed
    {
        return $this->readPrimary($use, $select, 'consistent', true);
    }

    /** 授权、会话、RBAC 与权限范围固定写主连接。 */
    public function forAuthz(DatabaseUse $use): Connection
    {
        $use->assertOpen();
        $connection = $this->primaryConnection();
        if ($use->noteConnection($this->definition->logicalName . ':primary')) {
            $this->deferConnectionCleanup($use, $connection, 'primary');
        }
        $this->metrics->noteReadRoute($this->definition->logicalName, 'primary', 'authz', 'authz');

        return $connection;
    }

    /**
     * 写入口固定主库；断线时结果按不明处理，绝不自动重放。
     * @template T
     * @param callable(Connection): T $operation
     * @return T
     */
    public function write(DatabaseUse $use, callable $operation): mixed
    {
        $use->pin();
        $connection = $this->primaryConnection();
        if ($use->noteConnection($this->definition->logicalName . ':primary')) {
            $this->deferConnectionCleanup($use, $connection, 'primary');
        }
        try {
            return Closure::fromCallable($operation)->__invoke($connection);
        } catch (\Throwable $error) {
            if ($this->isDependencyRefusal($error, $this->primaryConnection())) {
                throw DatabaseFailure::dependencyUnavailable($error);
            }
            if (DatabaseFailure::isConnectionFailure($error)) {
                $this->metrics->noteWriteUnknown($this->definition->logicalName);
                error_log(json_encode(['event' => 'db_write_outcome_unknown', 'logical_name' => $this->definition->logicalName], JSON_UNESCAPED_SLASHES) ?: 'db_write_outcome_unknown');
                throw DatabaseFailure::writeOutcomeUnknown($error);
            }
            throw $error;
        }
    }

    /**
     * 事务期间固定同一 DBAL 物理会话；嵌套语义由 DBAL 保存点承接。
     * @template T
     * @param callable(Connection): T $operation
     * @return T
     */
    public function transactional(DatabaseUse $use, callable $operation): mixed
    {
        $use->enterTransaction();
        $connection = $this->primaryConnection();
        if ($use->noteConnection($this->definition->logicalName . ':primary')) {
            $this->deferConnectionCleanup($use, $connection, 'primary');
        }
        try {
            return $connection->transactional(static fn (Connection $connection): mixed => Closure::fromCallable($operation)->__invoke($connection));
        } catch (\Throwable $error) {
            if ($this->isDependencyRefusal($error, $this->primaryConnection())) {
                throw DatabaseFailure::dependencyUnavailable($error);
            }
            if (DatabaseFailure::isConnectionFailure($error)) {
                $this->metrics->noteWriteUnknown($this->definition->logicalName);
                error_log(json_encode(['event' => 'db_write_outcome_unknown', 'logical_name' => $this->definition->logicalName], JSON_UNESCAPED_SLASHES) ?: 'db_write_outcome_unknown');
                throw DatabaseFailure::writeOutcomeUnknown($error);
            }
            throw $error;
        } finally {
            $use->leaveTransaction();
        }
    }

    public function definition(): ConnectionDefinition
    {
        return $this->definition;
    }

    /** SDK 内部同事务粘滞标记使用；不开放任意写入口。 */
    public function stickiness(): ?WriteStickiness
    {
        return $this->stickiness;
    }

    public function heartbeat(): ReplicaHeartbeat
    {
        return $this->heartbeat;
    }

    /** 心跳推进只能写本逻辑连接的写主；该入口不开放给业务 SQL。 */
    public function primaryForMaintenance(): Connection
    {
        return $this->primaryConnection();
    }

    /** 心跳进程复用同一路由器内懒建的一主一从连接账本采样。 */
    public function sampleReplica(): ReplicaSample
    {
        if ($this->replicaFactory === null) {
            return ReplicaSample::unavailable(self::monotonicTime());
        }

        return ReplicaHeartbeatWorker::sample($this->primaryConnection(), $this->replicaConnection(), $this->definition);
    }

    private function canUseReplica(DatabaseUse $use): bool
    {
        if ($use->pinned() || $use->transactional() || $this->replicaFactory === null) {
            return false;
        }
        $subject = $use->subject();
        if (!$subject instanceof VerifiedDatabaseSubject || !$this->stickiness instanceof WriteStickiness) {
            return false;
        }
        $sample = $this->currentSample();
        $eligible = $this->heartbeat->observe($sample, $this->definition->maxLagSeconds);
        $this->metrics->noteReplica($this->definition->logicalName, $sample->lagSeconds(), $eligible);
        if (!$eligible || $this->selector->select($this->definition, $sample) === null) {
            return false;
        }
        try {
            return $this->stickiness->allowsReplica($subject);
        } catch (\Throwable) {
            return false;
        }
    }



    /** MySQL 1290 必须经 read_only/super_read_only 角色探针复核；其他 1290 保持原业务错误。 */
    private function isDependencyRefusal(\Throwable $error, Connection $connection): bool
    {
        if (DatabaseFailure::isReadOnlyFailure($error)) {
            return true;
        }
        if ($this->definition->driver !== 'pdo_mysql') {
            return false;
        }
        $previous = $error;
        $candidate = false;
        while ($previous instanceof \Throwable) {
            if ($previous instanceof \PDOException && PdoError::isMysqlReadOnly($previous)) {
                $candidate = true;
                break;
            }
            $previous = $previous->getPrevious();
        }
        if (!$candidate) {
            return false;
        }
        try {
            $value = $connection->fetchOne('SELECT @@read_only = 1 OR @@super_read_only = 1');

            return $value === true || $value === 1 || $value === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** 采样周期 2 秒；同一样本不会因高频读被重复计成多次健康证据。 */
    private function currentSample(): ReplicaSample
    {
        $now = self::monotonicTime();
        if ($this->lastSample instanceof ReplicaSample && $now - $this->lastSampleAt < 2.0) {
            return $this->lastSample;
        }
        try {
            $sample = ($this->sampleProvider)();
        } catch (\Throwable) {
            $sample = ReplicaSample::unavailable($now);
        }
        $this->lastSample = $sample;
        $this->lastSampleAt = $now;

        return $sample;
    }

    /**
     * @template T
     * @param callable(ReplicaReader): T $select
     * @return T
     */
    private function readPrimary(DatabaseUse $use, callable $select, string $reason, bool $retry): mixed
    {
        $connection = $this->primaryConnection();
        if ($use->noteConnection($this->definition->logicalName . ':primary')) {
            $this->deferConnectionCleanup($use, $connection, 'primary');
        }
        $this->metrics->noteReadRoute($this->definition->logicalName, 'primary', $reason, 'select');
        try {
            return Closure::fromCallable($select)->__invoke(new ReplicaReader($connection, $this->definition->logicalName, 'primary', $this->metrics));
        } catch (\Throwable $error) {
            if (!$retry || !DatabaseFailure::isConnectionFailure($error)) {
                throw $error;
            }
            $this->metrics->noteConnectionFailure($this->definition->logicalName, 'primary', 'connect');
            return Closure::fromCallable($select)->__invoke(new ReplicaReader($connection, $this->definition->logicalName, 'primary', $this->metrics));
        }
    }

    /** 执行单元收尾时清掉该次实际使用连接的残留事务；失败按清理失败抛出。 */
    private function deferConnectionCleanup(DatabaseUse $use, Connection $connection, string $role): void
    {
        $logicalName = $this->definition->logicalName;
        $use->defer(static function () use ($connection, $logicalName, $role): void {
            if (!$connection->isTransactionActive()) {
                return;
            }
            $levels = max(1, $connection->getTransactionNestingLevel());
            for ($index = 0; $index < $levels && $connection->isTransactionActive(); $index++) {
                try {
                    $connection->rollBack();
                } catch (\Throwable) {
                    break;
                }
            }
            if ($connection->isTransactionActive()) {
                try {
                    $connection->close();
                } catch (\Throwable) {
                    // 关闭失败仍以下方清理失败为准，不吞掉事务残留事实。
                }
            }

            throw new Exception\TransactionResidueException($logicalName . ':' . $role . ' 执行单元结束存在未提交事务，已回滚并拒绝复用结果');
        });
    }

    private function primaryConnection(): Connection
    {
        return ($this->primaryFactory)();
    }

    private function replicaConnection(): Connection
    {
        $factory = $this->replicaFactory;
        if ($factory === null) {
            throw new \LogicException('副本连接未配置');
        }

        $connection = Closure::fromCallable($factory)->__invoke();
        if (!$connection instanceof Connection) {
            throw new \LogicException('副本连接工厂返回类型非法');
        }

        return $connection;
    }
    /** 样本存活只使用单调时钟，避免系统时间回拨造成资格误判。 */
    private static function monotonicTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

}
