<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Observability;

/**
 * 单个 Webman Worker 的资源与运行态只读快照（8.2 / O2 / P6）。
 * 所有字段均为低基数进程指标，不包含任何请求、租户或用户身份字段。
 */
final readonly class WorkerSnapshot
{
    public const HTTP_RSS_CAP_BYTES = 268435456;
    public const STREAM_RSS_CAP_BYTES = 536870912;
    public const TASK_RSS_CAP_BYTES = 536870912;
    public const LIFECYCLE_RSS_CAP_BYTES = 536870912;
    public const DEFAULT_GROWTH_LIMIT = 0.10;

    public function __construct(
        public int $pid,
        public string $role,
        public int $startedAt,
        public int $uptimeSeconds,
        public int $requestsHandled,
        public int $phpMemoryBytes,
        public int $phpPeakBytes,
        public int $rssBytes,
        public int $rssBaselineBytes,
        public float $rssGrowthRatio,
        public int $openFds,
        public int $watermarkBytes,
        public bool $draining,
    ) {
    }

    /** 按 8.2 角色红线返回该 Worker 的建议稳态 RSS 上限（字节）。 */
    public function roleRssCap(): int
    {
        return match ($this->role) {
            'stream' => self::STREAM_RSS_CAP_BYTES,
            'task' => self::TASK_RSS_CAP_BYTES,
            'lifecycle' => self::LIFECYCLE_RSS_CAP_BYTES,
            default => self::HTTP_RSS_CAP_BYTES,
        };
    }

    public function exceedsGrowthLimit(float $maxRatio = self::DEFAULT_GROWTH_LIMIT): bool
    {
        return $this->rssBaselineBytes > 0 && $this->rssGrowthRatio > $maxRatio;
    }

    public function exceedsRssCap(?int $capBytes = null): bool
    {
        $limit = $capBytes ?? $this->roleRssCap();

        return $limit > 0 && $this->rssBytes > $limit;
    }

    /**
     * @return array{
     *     pid: int,
     *     role: string,
     *     started_at: int,
     *     uptime_seconds: int,
     *     requests_handled: int,
     *     php_memory_bytes: int,
     *     php_peak_bytes: int,
     *     rss_bytes: int,
     *     rss_baseline_bytes: int,
     *     rss_growth_ratio: float,
     *     open_fds: int,
     *     watermark_bytes: int,
     *     draining: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'pid' => $this->pid,
            'role' => $this->role,
            'started_at' => $this->startedAt,
            'uptime_seconds' => $this->uptimeSeconds,
            'requests_handled' => $this->requestsHandled,
            'php_memory_bytes' => $this->phpMemoryBytes,
            'php_peak_bytes' => $this->phpPeakBytes,
            'rss_bytes' => $this->rssBytes,
            'rss_baseline_bytes' => $this->rssBaselineBytes,
            'rss_growth_ratio' => $this->rssGrowthRatio,
            'open_fds' => $this->openFds,
            'watermark_bytes' => $this->watermarkBytes,
            'draining' => $this->draining,
        ];
    }
}
