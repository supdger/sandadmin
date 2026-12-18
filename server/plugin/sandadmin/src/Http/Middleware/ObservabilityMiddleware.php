<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Infra\Observability\HttpMetrics;
use Sandadmin\Infra\Observability\MetricsRegistry;
use support\Container;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/** 请求耗时、吞吐与 5xx 指标收口；异常冒泡时也按 500 记账，不漏掉错误率。 */
final class ObservabilityMiddleware implements MiddlewareInterface
{
    private readonly HttpMetrics $metrics;

    public function __construct(?HttpMetrics $metrics = null)
    {
        if ($metrics instanceof HttpMetrics) {
            $this->metrics = $metrics;
            return;
        }
        $registry = null;
        if (class_exists(Container::class)) {
            try {
                $candidate = Container::get(MetricsRegistry::class);
                $registry = $candidate instanceof MetricsRegistry ? $candidate : null;
            } catch (\Throwable) {
                $registry = null;
            }
        }

        $this->metrics = new HttpMetrics($registry ?? new MetricsRegistry());
    }

    public function process(Request $request, callable $handler): Response
    {
        $started = microtime(true);
        $response = null;
        $failed = false;
        try {
            $response = ($handler)($request);
            if (!$response instanceof Response) {
                throw new \RuntimeException('Observability middleware downstream must return Response');
            }

            return $response;
        } catch (\Throwable $error) {
            $failed = true;
            throw $error;
        } finally {
            $observed = $response instanceof Response ? $response : null;
            $this->metrics->observe($request, $observed, microtime(true) - $started, $failed);
        }
    }
}
