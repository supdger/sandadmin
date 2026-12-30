<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Observability\MetricsRegistry;

/**
 * 数据库连接预算评估与运行期并发预算守卫（D2 / 8.5 / 9.5）：
 * 1. 装配前按公式 total = processes × (host_per_process + plugin_per_process) 复算，
 *    峰值连接占比不得超过数据库 max_connections 的 70%；
 * 2. 运行期在进程内限制并发占用槽位，预算耗尽时立即拒绝，不无限阻塞等待。
 */
final class ConnectionBudget
{
    public const DEFAULT_LIMIT_RATIO = 0.70;

    /** 默认 Web 进程上限：PostgreSQL 默认 max_connections=100，红线 70、每进程 4 条、预留 4 个辅助进程。 */
    public const DEFAULT_WEB_WORKER_CAP = 13;

    private int $active = 0;

    public function __construct(
        private readonly int $capacity,
        private readonly ?MetricsRegistry $metrics = null,
    ) {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('单进程连接预算上限必须是正整数');
        }
    }

    /** 未显式配置时的 Web 进程数；多核机器不能让默认值撑破默认数据库的连接红线。 */
    public static function defaultWebWorkers(int $cpuCount): int
    {
        return max(1, min($cpuCount * 4, self::DEFAULT_WEB_WORKER_CAP));
    }

    /**
     * 静态容量复算：核验总连接需求是否在数据库上限的安全比例（默认 70%）以内。
     *
     * @return array{
     *     ok: bool,
     *     processes: int,
     *     per_process: int,
     *     required: int,
     *     limit: int,
     *     max_connections: int,
     *     utilization: float,
     *     max_processes: int
     * }
     */
    public static function evaluate(
        int $processes,
        int $hostPerProcess,
        int $pluginPerProcess,
        int $maxConnections,
        float $limitRatio = self::DEFAULT_LIMIT_RATIO,
    ): array {
        if ($processes < 1) {
            throw new \InvalidArgumentException('进程数必须是正整数');
        }
        if ($hostPerProcess < 1 || $pluginPerProcess < 0) {
            throw new \InvalidArgumentException('每进程连接基数配置非法');
        }
        if ($maxConnections < 1) {
            throw new \InvalidArgumentException('数据库最大连接数必须是正整数');
        }
        if ($limitRatio <= 0.0 || $limitRatio > 1.0) {
            throw new \InvalidArgumentException('连接预算红线比例必须在 (0, 1] 区间内');
        }

        $perProcess = $hostPerProcess + $pluginPerProcess;
        $required = $processes * $perProcess;
        $limit = (int) floor($maxConnections * $limitRatio);
        $utilization = round($required / $maxConnections, 4);
        $maxProcesses = intdiv($limit, $perProcess);

        return [
            'ok' => $required <= $limit,
            'processes' => $processes,
            'per_process' => $perProcess,
            'required' => $required,
            'limit' => $limit,
            'max_connections' => $maxConnections,
            'utilization' => $utilization,
            'max_processes' => $maxProcesses,
        ];
    }

    /**
     * 从契约产物 connection-budget.generated.json 加载每进程连接基数并复算。
     *
     * @return array{
     *     ok: bool,
     *     processes: int,
     *     per_process: int,
     *     required: int,
     *     limit: int,
     *     max_connections: int,
     *     utilization: float,
     *     max_processes: int
     * }
     */
    public static function evaluateFile(
        string $budgetFile,
        int $processes,
        int $maxConnections,
        float $limitRatio = self::DEFAULT_LIMIT_RATIO,
    ): array {
        if (!is_file($budgetFile)) {
            throw new \RuntimeException('连接预算产物文件不存在');
        }
        $raw = file_get_contents($budgetFile);
        if (!is_string($raw)) {
            throw new \RuntimeException('连接预算产物文件读取失败');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('连接预算产物 JSON 格式非法');
        }
        $hostPer = $decoded['host_per_process'] ?? null;
        $pluginPer = $decoded['plugin_per_process'] ?? null;
        if (!is_int($hostPer) || !is_int($pluginPer)) {
            throw new \RuntimeException('连接预算产物缺少整数字段');
        }

        return self::evaluate($processes, $hostPer, $pluginPer, $maxConnections, $limitRatio);
    }

    /**
     * 申请一个运行期连接预算槽位；超限时立即可控拒绝，避免无限排队雪崩。
     */
    public function acquire(): void
    {
        if ($this->active >= $this->capacity) {
            $this->metrics?->increment('sandadmin_db_budget_rejected_total', [
                'worker_pid' => MetricsRegistry::resolveWorkerPid(),
            ]);
            throw new ConnectionAccessException('进程数据库连接预算已耗尽，拒绝继续分配');
        }
        $this->active++;
        $this->recordActive();
    }

    public function release(): void
    {
        $this->active = max(0, $this->active - 1);
        $this->recordActive();
    }

    /**
     * 在预算槽位内执行回调，异常时保证释放槽位不泄漏。
     *
     * @template T
     * @param \Closure(): T $action
     * @return T
     */
    public function run(\Closure $action): mixed
    {
        $this->acquire();
        try {
            return $action->__invoke();
        } finally {
            $this->release();
        }
    }

    public function active(): int
    {
        return $this->active;
    }

    public function capacity(): int
    {
        return $this->capacity;
    }

    private function recordActive(): void
    {
        $this->metrics?->setGauge('sandadmin_db_budget_active', [
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ], (float) $this->active);
    }
}
