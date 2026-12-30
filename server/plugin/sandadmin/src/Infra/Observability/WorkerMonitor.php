<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Observability;

use Closure;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;

/**
 * Webman Worker 资源与运行态观测器（8.2 / O2 / P5 / P6）：
 * 采集真实进程 RSS、PHP 分配内存、文件描述符数、存活时长与 RSS 相对基线增长率，
 * 并以无身份低基数标签写入 Prometheus MetricsRegistry。
 */
final class WorkerMonitor
{
    public const DEFAULT_WARMUP_SECONDS = 900;

    private readonly string $role;

    private readonly int $startedAt;

    private readonly int $warmupSeconds;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @var Closure(): int */
    private readonly Closure $rssReader;

    /** @var Closure(): int */
    private readonly Closure $fdReader;

    /** @var Closure(): int */
    private readonly Closure $pidReader;

    private int $rssBaselineBytes = 0;

    private int $requestsHandled = 0;

    /**
     * @param string $role Worker 角色：http、stream、task、lifecycle
     * @param int $warmupSeconds RSS 基线锁定预热时长（秒），默认 15 分钟
     * @param null|Closure(): int $clock Unix 秒时钟，测试注入
     * @param null|Closure(): int $rssReader 真实 RSS 字节采集器，测试注入
     * @param null|Closure(): int $fdReader 打开文件描述符数量采集器，测试注入
     * @param null|Closure(): int $pidReader 进程号读取器，测试注入
     */
    public function __construct(
        string $role = 'http',
        int $warmupSeconds = self::DEFAULT_WARMUP_SECONDS,
        ?Closure $clock = null,
        ?Closure $rssReader = null,
        ?Closure $fdReader = null,
        ?Closure $pidReader = null,
    ) {
        if (preg_match('/^[a-z0-9_]{1,32}$/', $role) !== 1) {
            throw new \InvalidArgumentException('Worker 角色标识格式非法');
        }
        if ($warmupSeconds < 0) {
            throw new \InvalidArgumentException('预热时长不能为负数');
        }
        $this->role = $role;
        $this->warmupSeconds = $warmupSeconds;
        $this->clock = $clock ?? static fn (): int => time();
        $this->rssReader = $rssReader ?? self::readProcessRssBytes(...);
        $this->fdReader = $fdReader ?? self::readOpenFdCount(...);
        $this->pidReader = $pidReader ?? self::resolvePid(...);
        $this->startedAt = ($this->clock)();
    }

    public function noteRequest(): void
    {
        $this->requestsHandled++;
    }

    /** 显式锁定当前 RSS 作为增长率基准；已锁定后保持不变以防换基准掩盖泄漏。 */
    public function lockBaseline(?int $rssBytes = null): int
    {
        if ($this->rssBaselineBytes > 0) {
            return $this->rssBaselineBytes;
        }
        $sample = $rssBytes ?? ($this->rssReader)();
        if ($sample > 0) {
            $this->rssBaselineBytes = $sample;
        }

        return $this->rssBaselineBytes;
    }

    public function snapshot(?ProcessRecycle $recycle = null, ?WorkerDrain $drain = null): WorkerSnapshot
    {
        $now = ($this->clock)();
        $uptime = max(0, $now - $this->startedAt);
        $rssBytes = max(0, ($this->rssReader)());
        if ($this->rssBaselineBytes === 0 && $uptime >= $this->warmupSeconds && $rssBytes > 0) {
            $this->rssBaselineBytes = $rssBytes;
        }
        $growthRatio = $this->rssBaselineBytes > 0
            ? round(($rssBytes - $this->rssBaselineBytes) / $this->rssBaselineBytes, 4)
            : 0.0;
        $requests = max($this->requestsHandled, $recycle instanceof ProcessRecycle ? $recycle->requestsHandled() : 0);

        return new WorkerSnapshot(
            pid: ($this->pidReader)(),
            role: $this->role,
            startedAt: $this->startedAt,
            uptimeSeconds: $uptime,
            requestsHandled: $requests,
            phpMemoryBytes: memory_get_usage(true),
            phpPeakBytes: memory_get_peak_usage(true),
            rssBytes: $rssBytes,
            rssBaselineBytes: $this->rssBaselineBytes,
            rssGrowthRatio: $growthRatio,
            openFds: max(0, ($this->fdReader)()),
            watermarkBytes: $recycle instanceof ProcessRecycle ? $recycle->memoryWatermarkBytes() : 0,
            draining: $drain instanceof WorkerDrain && $drain->isDraining(),
        );
    }

    /** 将低基数 Worker 资源指标发布到 Prometheus 注册表。 */
    public function publishMetrics(
        MetricsRegistry $registry,
        ?ProcessRecycle $recycle = null,
        ?WorkerDrain $drain = null,
    ): WorkerSnapshot {
        $snapshot = $this->snapshot($recycle, $drain);
        $pidLabel = (string) $snapshot->pid;
        $baseLabels = ['worker_pid' => $pidLabel];
        $roleLabels = ['worker_pid' => $pidLabel, 'role' => $snapshot->role];

        $registry->setGauge('sandadmin_worker_memory_bytes', $baseLabels, (float) $snapshot->phpMemoryBytes);
        $registry->setGauge('sandadmin_worker_memory_peak_bytes', $baseLabels, (float) $snapshot->phpPeakBytes);
        $registry->setGauge('sandadmin_worker_rss_bytes', $roleLabels, (float) $snapshot->rssBytes);
        $registry->setGauge('sandadmin_worker_rss_baseline_bytes', $roleLabels, (float) $snapshot->rssBaselineBytes);
        $registry->setGauge('sandadmin_worker_rss_growth_ratio', $roleLabels, $snapshot->rssGrowthRatio);
        $registry->setGauge('sandadmin_worker_uptime_seconds', $roleLabels, (float) $snapshot->uptimeSeconds);
        $registry->setCounter('sandadmin_worker_requests_total', $roleLabels, (float) $snapshot->requestsHandled);
        $registry->setGauge('sandadmin_worker_open_fds', $roleLabels, (float) $snapshot->openFds);
        $registry->setGauge('sandadmin_worker_draining', $roleLabels, $snapshot->draining ? 1.0 : 0.0);
        if ($snapshot->watermarkBytes > 0) {
            $registry->setGauge('sandadmin_worker_memory_watermark_bytes', $roleLabels, (float) $snapshot->watermarkBytes);
        }

        return $snapshot;
    }

    /** 解析 Linux /proc/self/status 中的 VmRSS 行（KiB 转为字节）。 */
    public static function parseProcStatusRss(string $content): ?int
    {
        if (preg_match('/^VmRSS:\s+(\d+)\s+kB$/mi', $content, $match) !== 1) {
            return null;
        }

        return ((int) $match[1]) * 1024;
    }

    /** 读取当前进程真实 RSS；非 Linux 或 procfs 不可用时退回 PHP allocator 占用。 */
    public static function readProcessRssBytes(): int
    {
        if (is_readable('/proc/self/status')) {
            $raw = @file_get_contents('/proc/self/status');
            if (is_string($raw)) {
                $rss = self::parseProcStatusRss($raw);
                if ($rss !== null && $rss > 0) {
                    return $rss;
                }
            }
        }

        return memory_get_usage(true);
    }

    /** 统计当前进程打开的文件描述符数；不可读取时返回 0。 */
    public static function readOpenFdCount(): int
    {
        foreach (['/proc/self/fd', '/dev/fd'] as $directory) {
            if (!is_dir($directory) || !is_readable($directory)) {
                continue;
            }
            $entries = @scandir($directory);
            if (!is_array($entries)) {
                continue;
            }

            return max(0, count($entries) - 2);
        }

        return 0;
    }

    private static function resolvePid(): int
    {
        $pid = function_exists('posix_getpid') ? posix_getpid() : getmypid();

        return is_int($pid) ? $pid : 0;
    }
}
