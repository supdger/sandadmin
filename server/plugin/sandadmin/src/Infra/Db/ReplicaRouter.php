<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Closure;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Observability\MetricsRegistry;

/**
 * 主从读写路由与从库故障回主治理（D1 / 8.5）：
 * 写操作与强一致读恒走主库；本请求发生写后自动粘滞主库（read-your-writes）；
 * 从库连接故障立即进入冷却窗口并自动回退主库重放安全只读查询，冷却期满后自动恢复探活。
 */
final class ReplicaRouter
{
    public const DEFAULT_COOLDOWN_SECONDS = 5.0;

    /** @var Closure(): Connection */
    private readonly Closure $primaryProvider;

    /** @var null|Closure(): Connection */
    private readonly ?Closure $replicaProvider;

    /** @var Closure(): float */
    private readonly Closure $clock;

    private bool $stickyPrimary = false;

    private float $unhealthyUntil = 0.0;

    private int $fallbackCount = 0;

    /**
     * @param Closure(): Connection $primaryProvider 主库连接提供者
     * @param null|Closure(): Connection $replicaProvider 只读副本连接提供者，空表示单主部署
     * @param float $cooldownSeconds 从库故障退避窗口（秒），默认 5 秒
     * @param null|Closure(): float $clock 单调时钟，测试注入
     */
    public function __construct(
        Closure $primaryProvider,
        ?Closure $replicaProvider = null,
        private readonly float $cooldownSeconds = self::DEFAULT_COOLDOWN_SECONDS,
        private readonly ?MetricsRegistry $metrics = null,
        ?Closure $clock = null,
    ) {
        if ($cooldownSeconds <= 0.0) {
            throw new \InvalidArgumentException('从库故障退避窗口必须是正数秒');
        }
        $this->primaryProvider = $primaryProvider;
        $this->replicaProvider = $replicaProvider;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** 写连接恒走主库，并在当前请求周期内开启写后读粘性。 */
    public function write(): Connection
    {
        $this->stickyPrimary = true;

        return ($this->primaryProvider)();
    }

    /**
     * 只读连接选择：强一致读、本请求已写、未配置从库或从库处于故障退避期时走主库。
     */
    public function read(bool $strong = false): Connection
    {
        if ($this->shouldUseReplica($strong) && $this->replicaProvider instanceof Closure) {
            return ($this->replicaProvider)();
        }

        return ($this->primaryProvider)();
    }

    /**
     * 安全只读执行器：从库出现连接故障时立即标记退避并自动回退主库重放一次；
     * 非连接故障（如语法/权限/业务异常）或主库本身失败原样抛出。
     *
     * @template T
     * @param Closure(Connection): T $action
     * @return T
     */
    public function runRead(Closure $action, bool $strong = false): mixed
    {
        if (!$this->shouldUseReplica($strong) || !$this->replicaProvider instanceof Closure) {
            return $action->__invoke(($this->primaryProvider)());
        }

        try {
            return $action->__invoke(($this->replicaProvider)());
        } catch (\Throwable $error) {
            if (!DatabaseFailure::isConnectionFailure($error)) {
                throw $error;
            }
            $this->tripReplica();

            return $action->__invoke(($this->primaryProvider)());
        }
    }

    /**
     * 写执行器：恒走主库，标记写粘性，严禁静默重试非幂等写操作。
     *
     * @template T
     * @param Closure(Connection): T $action
     * @return T
     */
    public function runWrite(Closure $action): mixed
    {
        return $action->__invoke($this->write());
    }

    /** 请求或任务周期结束时必须清理写后读粘性，严禁跨请求残留。 */
    public function resetRequest(): void
    {
        $this->stickyPrimary = false;
    }

    public function hasReplica(): bool
    {
        return $this->replicaProvider instanceof Closure;
    }

    public function isStickyPrimary(): bool
    {
        return $this->stickyPrimary;
    }

    public function isReplicaHealthy(): bool
    {
        if (!$this->replicaProvider instanceof Closure) {
            return false;
        }
        $healthy = ($this->clock)() >= $this->unhealthyUntil;
        if ($healthy && $this->unhealthyUntil > 0.0) {
            $this->unhealthyUntil = 0.0;
            $this->metrics?->setGauge('sandadmin_db_replica_healthy', [
                'worker_pid' => MetricsRegistry::resolveWorkerPid(),
            ], 1.0);
        }

        return $healthy;
    }

    public function fallbackCount(): int
    {
        return $this->fallbackCount;
    }

    private function shouldUseReplica(bool $strong): bool
    {
        return !$strong && !$this->stickyPrimary && $this->isReplicaHealthy();
    }

    private function tripReplica(): void
    {
        $this->unhealthyUntil = ($this->clock)() + $this->cooldownSeconds;
        $this->fallbackCount++;
        $this->metrics?->increment('sandadmin_db_replica_fallback_total', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ]);
        $this->metrics?->setGauge('sandadmin_db_replica_healthy', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ], 0.0);
    }
}
