<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Closure;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Result;
use Sandadmin\Infra\Observability\MetricsRegistry;

/**
 * 宿主默认逻辑连接：executeQuery 普通读优先走副本，写操作、prepare 与事务恒走主库；
 * 一旦写主库，本逻辑连接在请求边界前保持写后读粘滞。副本连接故障只对安全读回主重放一次。
 *
 * @phpstan-import-type Params from DriverManager
 * @phpstan-import-type WrapperParameterTypeArray from Connection
 */
final class RoutedProcessConnection extends PrimaryReadReplicaConnection
{
    private readonly TransactionGuard $transactionGuard;

    private float $replicaUnhealthyUntil = 0.0;

    /**
     * @phpstan-param Params $params
     */
    public function __construct(
        array $params,
        Driver $driver,
        ?Configuration $config = null,
        private readonly ?ProcessDatabase $primaryDatabase = null,
        private readonly ?MetricsRegistry $metrics = null,
        private readonly float $replicaCooldownSeconds = ReplicaRouter::DEFAULT_COOLDOWN_SECONDS,
    ) {
        parent::__construct($params, $driver, $config);
        if (!$this->primaryDatabase instanceof ProcessDatabase) {
            throw new \InvalidArgumentException('主从路由连接必须绑定主库物理连接账本');
        }
        $primary = $this->primaryDatabase;
        $this->transactionGuard = new TransactionGuard(
            TransactionGuard::DEFAULT_WARN_SECONDS,
            $metrics,
            null,
            static function () use ($primary): void {
                $primary->isolateAfterCleanupFailure();
            },
        );
    }

    /**
     * 普通读走副本；副本连接故障只在这里回主重放一次，业务/语法/权限错误不重放。
     *
     * @param list<mixed>|array<string, mixed> $params
     * @phpstan-param WrapperParameterTypeArray $types
     */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        if (!self::isReplicaSafeRead($sql)) {
            $this->ensureConnectedToPrimary();
        }
        try {
            return parent::executeQuery($sql, $params, $types, $qcp);
        } catch (\Throwable $error) {
            if ($this->isConnectedToPrimary() || !DatabaseFailure::isConnectionFailure($error)) {
                throw $error;
            }
            $this->tripReplica();
            $this->ensureConnectedToPrimary();

            return parent::executeQuery($sql, $params, $types, $qcp);
        }
    }

    /**
     * @template T
     * @param Closure(Connection): T $func
     * @return T
     */
    public function transactional(Closure $func): mixed
    {
        return $this->transactionGuard->run($this, $func);
    }

    /** 原生 PDO 可能用于写侧幂等或会话控制，必须恒取主库，禁止误拿副本。 */
    public function getNativeConnection()
    {
        $this->ensureConnectedToPrimary();

        return parent::getNativeConnection();
    }

    /**
     * 主库物理连接账本：方言元数据等控制面探测只许经它访问主库。
     * 直接在路由连接上隐式 connect 会命中副本，副本故障会被放大成主库可用也失败。
     */
    public function primaryDatabase(): ProcessDatabase
    {
        return $this->primaryDatabase;
    }

    protected function performConnect(?string $connectionName = null): DriverConnection
    {
        if (($connectionName ?? 'replica') === 'replica' && !$this->replicaHealthy()) {
            $connectionName = 'primary';
        }

        return parent::performConnect($connectionName);
    }

    /** 只有明确只读起始动词允许上副本；WITH 可藏写 CTE，保守回主。 */
    private static function isReplicaSafeRead(string $sql): bool
    {
        return preg_match('/^\s*(select|show|explain|describe)\b/i', $sql) === 1;
    }

    private function replicaHealthy(): bool
    {
        if ($this->replicaUnhealthyUntil <= 0.0) {
            return true;
        }
        if (microtime(true) < $this->replicaUnhealthyUntil) {
            return false;
        }
        $this->replicaUnhealthyUntil = 0.0;
        $this->metrics?->setGauge('sandadmin_db_replica_healthy', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ], 1.0);

        return true;
    }

    private function tripReplica(): void
    {
        $this->replicaUnhealthyUntil = microtime(true) + $this->replicaCooldownSeconds;
        $this->metrics?->increment('sandadmin_db_replica_fallback_total', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ]);
        $this->metrics?->setGauge('sandadmin_db_replica_healthy', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ], 0.0);
    }
}
