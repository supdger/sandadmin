<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Observability;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\MetricsController;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Infra\Observability\WorkerMonitor;
use Sandadmin\Infra\Observability\WorkerSnapshot;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;
use support\Request;

final class WorkerMonitorTest extends TestCase
{
    public function testParsesLinuxProcStatusVmRss(): void
    {
        $status = "Name:\tphp\nVmSize:\t312400 kB\nVmRSS:\t65536 kB\nThreads:\t1\n";
        self::assertSame(65536 * 1024, WorkerMonitor::parseProcStatusRss($status));
        self::assertNull(WorkerMonitor::parseProcStatusRss("Name:\tphp\n"));
    }

    public function testTracksBaselineGrowthAndRoleCaps(): void
    {
        $now = 1000;
        $rss = 100 * 1024 * 1024;
        $fds = 24;
        $monitor = new WorkerMonitor(
            role: 'http',
            warmupSeconds: 900,
            clock: static function () use (&$now): int {
                return $now;
            },
            rssReader: static function () use (&$rss): int {
                return $rss;
            },
            fdReader: static function () use (&$fds): int {
                return $fds;
            },
            pidReader: static fn (): int => 4321,
        );

        // 预热期内不锁定基线。
        $beforeWarmup = $monitor->snapshot();
        self::assertSame(0, $beforeWarmup->rssBaselineBytes);
        self::assertSame(0.0, $beforeWarmup->rssGrowthRatio);
        self::assertFalse($beforeWarmup->exceedsGrowthLimit());

        // 预热满 15 分钟后锁定基线。
        $now = 1900;
        $atWarmup = $monitor->snapshot();
        self::assertSame(100 * 1024 * 1024, $atWarmup->rssBaselineBytes);
        self::assertSame(900, $atWarmup->uptimeSeconds);
        self::assertSame(24, $atWarmup->openFds);

        // RSS 增长 15% 超过 10% 红线，且增长到 270MiB 超过 http 256MiB 建议上限。
        $rss = 115 * 1024 * 1024;
        $grown = $monitor->snapshot();
        self::assertSame(0.15, $grown->rssGrowthRatio);
        self::assertTrue($grown->exceedsGrowthLimit());
        self::assertFalse($grown->exceedsRssCap());

        $rss = 270 * 1024 * 1024;
        $overCap = $monitor->snapshot();
        self::assertTrue($overCap->exceedsRssCap());
        self::assertSame(WorkerSnapshot::HTTP_RSS_CAP_BYTES, $overCap->roleRssCap());
    }

    public function testProcessRecycleTriggersOnInjectedRssWatermarkAndPublishesMetrics(): void
    {
        $metrics = new MetricsRegistry();
        $signals = [];
        $rss = 220 * 1024 * 1024;

        $recycle = new ProcessRecycle(
            maxRequests: 1000,
            memoryWatermarkBytes: 200 * 1024 * 1024,
            metrics: $metrics,
            history: null,
            signalAvailable: static fn (): bool => true,
            sendSignal: static function (int $pid, int $signal) use (&$signals): bool {
                $signals[] = [$pid, $signal];

                return true;
            },
            memoryReader: static function () use (&$rss): int {
                return $rss;
            },
        );

        $recycle->noteRequest();
        $recycle->noteRequest();
        $recycle->checkMemory();

        self::assertSame(2, $recycle->requestsHandled());
        self::assertTrue($recycle->isRecycleRequested());
        self::assertCount(1, $signals);
        self::assertSame(SIGUSR2, $signals[0][1]);

        $now = 500;
        $monitor = new WorkerMonitor(
            role: 'stream',
            warmupSeconds: 0,
            clock: static function () use (&$now): int {
                return $now;
            },
            rssReader: static fn (): int => 220 * 1024 * 1024,
            fdReader: static fn (): int => 48,
            pidReader: static fn (): int => 9001,
        );
        $drain = new WorkerDrain(null, 30);

        $controller = new MetricsController(
            registry: $metrics,
            token: 'metrics-secret',
            history: null,
            monitor: $monitor,
            recycle: $recycle,
            drain: $drain,
        );
        $request = new Request("GET /metrics HTTP/1.1\r\nHost: 127.0.0.1\r\nAuthorization: Bearer metrics-secret\r\n\r\n");
        $response = $controller->index($request);

        self::assertSame(200, $response->getStatusCode());
        $body = $response->rawBody();
        self::assertStringContainsString('sandadmin_worker_rss_bytes{role="stream",worker_pid="9001"}', $body);
        self::assertStringContainsString('sandadmin_worker_open_fds{role="stream",worker_pid="9001"} 48', $body);
        self::assertStringContainsString('sandadmin_worker_requests_total{role="stream",worker_pid="9001"} 2', $body);
        self::assertStringContainsString('sandadmin_worker_memory_watermark_bytes{role="stream",worker_pid="9001"}', $body);
        self::assertStringContainsString('sandadmin_worker_draining{role="stream",worker_pid="9001"} 0', $body);
    }

    public function testReadinessCheckerRespectsOptionalRuntimeBudgetProbe(): void
    {
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 10, 'pending' => 0, 'current' => '0010', 'expected' => '0010'],
            null,
            static fn (): bool => true,
            static fn (): bool => false,
        );

        $report = $checker->check();
        self::assertFalse($report->ready());
        self::assertSame(['status' => 'fail'], $report->checks()['runtime_budget'] ?? null);
    }
}
