<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Observability;

use Webman\Http\Request;
use Webman\Http\Response;

/** HTTP 指标归类器：只保留方法、契约路由模板与状态段，绝不写路径参数、查询串、租户或用户。 */
final class HttpMetrics
{
    /** @var list<float> 秒 */
    private const DURATION_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0];

    public function __construct(private readonly MetricsRegistry $registry)
    {
    }

    public function observe(Request $request, ?Response $response, float $seconds, bool $failed = false): void
    {
        $status = $response instanceof Response ? (int) $response->getStatusCode() : 500;
        if ($failed && $status < 500) {
            $status = 500;
        }
        $route = $this->routeTemplate($request);
        $labels = [
            'method' => strtoupper($request->method()),
            'route' => $route,
            'status_class' => intdiv($status, 100) . 'xx',
            'worker_pid' => MetricsRegistry::resolveWorkerPid(),
        ];
        $this->registry->increment('sandadmin_http_requests_total', $labels);
        $this->registry->observe('sandadmin_http_request_duration_seconds', max(0.0, $seconds), self::DURATION_BUCKETS, $labels);
        if ($status >= 500) {
            $this->registry->increment('sandadmin_http_errors_total', [
                'method' => $labels['method'],
                'route' => $labels['route'],
                'worker_pid' => $labels['worker_pid'],
            ]);
        }
    }

    public function routeTemplate(Request $request): string
    {
        $path = $this->rawPath($request);
        if ($this->isHighRisk($path)) {
            return 'high-risk';
        }
        try {
            $template = $request->route->getPath();
            if (str_starts_with($template, '/')) {
                return $template;
            }
        } catch (\Error) {
            // webman 的 PHPDoc 把 route 标成非空；fallback/默认路由实际会放 null。
        }

        return $path === '' ? 'unmatched' : 'unrouted';
    }

    private function rawPath(Request $request): string
    {
        $path = strtolower((string) $request->path());

        return str_contains($path, '?') ? (string) strstr($path, '?', true) : $path;
    }

    /** 高危接口只保留类别标签，避免路径细节、账号状态或安全功能使用量在抓取面展开。 */
    private function isHighRisk(string $path): bool
    {
        foreach (['/auth/', '/password', '/token', '/session', '/mcp', '/reset-password', '/sudo'] as $needle) {
            if (str_contains($path, $needle)) {
                return true;
            }
        }

        return false;
    }
}
