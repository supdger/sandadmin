<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Infra\Observability\WorkerMonitor;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;
use Sandadmin\Infra\Runtime\WorkerRecycleHistory;
use support\Container;
use support\Request;
use support\Response;

/** Prometheus 文本导出端点；只导出无身份低基数指标，worker 明细按进程标签区分。 */
final class MetricsController
{
    public function __construct(
        private readonly ?MetricsRegistry $registry = null,
        private readonly ?string $token = null,
        private readonly ?WorkerRecycleHistory $history = null,
        private readonly ?WorkerMonitor $monitor = null,
        private readonly ?ProcessRecycle $recycle = null,
        private readonly ?WorkerDrain $drain = null,
    ) {
    }

    public function index(Request $request): Response
    {
        if (!$this->isAllowed($request)) {
            return new Response(403, ['Content-Type' => 'text/plain; charset=utf-8'], "forbidden\n");
        }
        $registry = $this->registry ?? $this->sharedRegistry();
        $monitor = $this->monitor ?? $this->sharedMonitor();
        $monitor->publishMetrics($registry, $this->recycle, $this->drain);
        $this->applyRecycleTotals($registry);

        return new Response(200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $registry->render());
    }

    /** 只认配置的 Bearer 令牌；空配置直接关闭抓取，避免同机反向代理把内网指标转给外部。 */
    private function isAllowed(Request $request): bool
    {
        $configured = $this->token ?? (function_exists('config') ? config('plugin.sandadmin.observability.metrics_token', '') : '');
        $expected = is_string($configured) ? trim($configured) : '';
        if ($expected === '') {
            return false;
        }
        $header = $request->header('authorization', '');

        return is_string($header)
            && str_starts_with($header, 'Bearer ')
            && hash_equals($expected, substr($header, 7));
    }

    /** 回收计数在旧 worker 退出后仍从单机账本回放；reason 只来自既有固定枚举。 */
    private function applyRecycleTotals(MetricsRegistry $registry): void
    {
        $history = $this->history ?? WorkerRecycleHistory::runtimeDefault();
        if (!$history instanceof WorkerRecycleHistory) {
            return;
        }
        foreach ($history->totals() as $reason => $total) {
            $registry->setCounter('sandadmin_worker_recycle_total', ['reason' => $reason], (float) $total);
        }
    }

    private function sharedMonitor(): WorkerMonitor
    {
        if (class_exists(Container::class)) {
            $candidate = Container::get(WorkerMonitor::class);
            if ($candidate instanceof WorkerMonitor) {
                return $candidate;
            }
        }

        return new WorkerMonitor();
    }

    private function sharedRegistry(): MetricsRegistry
    {
        if (class_exists(Container::class)) {
            $candidate = Container::get(MetricsRegistry::class);
            if ($candidate instanceof MetricsRegistry) {
                return $candidate;
            }
        }

        return new MetricsRegistry();
    }
}
