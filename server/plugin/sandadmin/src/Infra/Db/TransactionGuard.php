<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Closure;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Observability\MetricsRegistry;

/**
 * 事务边界守卫（D5 / T3 / 8.1）：
 * 强制校验事务进入/退出嵌套深度一致、异常全量回滚到进入前层级、
 * 并对超长事务记录指标，防止常驻 Worker 发生事务泄漏或长锁阻塞。
 */
final class TransactionGuard
{
    public const DEFAULT_WARN_SECONDS = 2.0;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var null|Closure(): void */
    private readonly ?Closure $isolateConnection;

    /**
     * @param float $warnSeconds 慢事务告警阈值（秒）
     * @param null|Closure(): float $clock 单调时钟，测试注入
     * @param null|Closure(): void $isolateConnection 回滚清理失败后的物理连接隔离回调
     */
    public function __construct(
        private readonly float $warnSeconds = self::DEFAULT_WARN_SECONDS,
        private readonly ?MetricsRegistry $metrics = null,
        ?Closure $clock = null,
        ?Closure $isolateConnection = null,
    ) {
        if ($warnSeconds <= 0.0) {
            throw new \InvalidArgumentException('慢事务阈值必须是正数秒');
        }
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->isolateConnection = $isolateConnection;
    }

    /**
     * @template T
     * @param Closure(Connection): T $action
     * @return T
     */
    public function run(Connection $connection, Closure $action, ?float $warnSeconds = null): mixed
    {
        $threshold = $warnSeconds ?? $this->warnSeconds;
        if ($threshold <= 0.0) {
            throw new \InvalidArgumentException('慢事务阈值必须是正数秒');
        }
        $baseDepth = $connection->getTransactionNestingLevel();
        $startedAt = ($this->clock)();
        $connection->beginTransaction();

        try {
            $result = $action->__invoke($connection);
            if ($connection->getTransactionNestingLevel() !== $baseDepth + 1) {
                $this->rollbackTo($connection, $baseDepth);
                throw new TransactionResidueException('事务回调内部存在未成对提交或回滚的嵌套事务');
            }
            $connection->commit();
        } catch (\Throwable $error) {
            $this->rollbackTo($connection, $baseDepth);
            $this->recordDuration($startedAt, $threshold, 'rolled_back');
            throw $error;
        }

        if ($connection->getTransactionNestingLevel() !== $baseDepth) {
            $this->rollbackTo($connection, $baseDepth);
            throw new TransactionResidueException('事务提交后嵌套层级未归位');
        }
        $this->recordDuration($startedAt, $threshold, 'committed');

        return $result;
    }

    /** 断言连接当前没有残留活动事务。 */
    public static function assertClean(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            throw new TransactionResidueException('检测到未关闭的活动事务');
        }
    }

    private function rollbackTo(Connection $connection, int $targetDepth): void
    {
        $cleanupFailed = false;
        while ($connection->getTransactionNestingLevel() > $targetDepth && $connection->isTransactionActive()) {
            try {
                $connection->rollBack();
            } catch (\Throwable) {
                $cleanupFailed = true;
                break;
            }
        }
        if ($connection->getTransactionNestingLevel() > $targetDepth && $connection->isTransactionActive()) {
            $cleanupFailed = true;
        }
        if (!$cleanupFailed) {
            return;
        }

        $this->metrics?->increment('sandadmin_db_transaction_cleanup_failures_total', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ]);
        try {
            if ($this->isolateConnection instanceof Closure) {
                ($this->isolateConnection)();
            }
        } catch (\Throwable) {
            // 隔离失败不能再抛出第二个异常覆盖原业务错误；连接已在指标中计数。
        }
        try {
            // 路由连接有自己的嵌套计数，只隔离主库账本清不掉。
            $connection->close();
        } catch (\Throwable) {
            // 同上，保留原业务错误。
        }
    }

    private function recordDuration(float $startedAt, float $threshold, string $outcome): void
    {
        if (!$this->metrics instanceof MetricsRegistry) {
            return;
        }
        $elapsed = max(0.0, ($this->clock)() - $startedAt);
        $labels = [
            'outcome' => $outcome,
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ];
        $this->metrics->observe(
            'sandadmin_db_transaction_duration_seconds',
            $elapsed,
            [0.01, 0.05, 0.1, 0.25, 0.5, 1.0, 2.0, 5.0],
            $labels,
        );
        if ($elapsed >= $threshold) {
            $this->metrics->increment('sandadmin_db_slow_transactions_total', $labels);
        }
    }
}
