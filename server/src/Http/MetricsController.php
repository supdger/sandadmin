<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Infra\Observability\MetricsRegistry;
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
    ) {
    }

    public function index(Request $request): Response
    {
        if (!$this->isAllowed($request)) {
            return new Response(403, ['Content-Type' => 'text/plain; charset=utf-8'], "forbidden\n");
        }
        $registry = $this->registry ?? $this->sharedRegistry();
        $pid = function_exists('posix_getpid') ? posix_getpid() : 0;
        $registry->setGauge('sandadmin_worker_memory_bytes', ['worker_pid' => (string) $pid], (float) memory_get_usage(true));
        $registry->setGauge('sandadmin_worker_memory_peak_bytes', ['worker_pid' => (string) $pid], (float) memory_get_peak_usage(true));
        $this->applyRecycleTotals($registry);

        return new Response(200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $registry->render());
    }

    /** 配置了令牌就只认 Bearer；未配置时只回本机回环抓取，避免把运行指标暴露到公网。 */
    private function isAllowed(Request $request): bool
    {
        $configured = $this->token ?? (function_exists('config') ? config('observability.metrics_token', '') : '');
        $expected = is_string($configured) ? trim($configured) : '';
        if ($expected !== '') {
            $header = $request->header('authorization', '');

            return is_string($header)
                && str_starts_with($header, 'Bearer ')
                && hash_equals($expected, substr($header, 7));
        }

        return in_array($request->getRemoteIp(), ['127.0.0.1', '::1'], true);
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
