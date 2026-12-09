<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Observability;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Observability\HttpMetrics;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Route\Route;

final class HttpMetricsTest extends TestCase
{
    public function testObservesRouteTemplateAndStatusClass(): void
    {
        $registry = new MetricsRegistry();
        $metrics = new HttpMetrics($registry);
        $request = self::request('GET /api/admin/v1/files/123456 HTTP/1.1');
        $request->route = new Route(['GET'], '/api/admin/v1/files/{file_id}', static function (): void {
        });

        $metrics->observe($request, new Response(200), 0.02);
        $text = $registry->render();

        self::assertStringContainsString('route="/api/admin/v1/files/{file_id}"', $text);
        self::assertStringContainsString('status_class="2xx"', $text);
        self::assertStringNotContainsString('123456', $text);
    }

    public function testHighRiskRouteIsCollapsed(): void
    {
        $registry = new MetricsRegistry();
        $metrics = new HttpMetrics($registry);
        $request = self::request('POST /api/admin/v1/auth/password/change HTTP/1.1');
        $request->route = new Route(['POST'], '/api/admin/v1/auth/password/change', static function (): void {
        });

        $metrics->observe($request, new Response(500), 0.01);
        $text = $registry->render();

        self::assertStringContainsString('route="high-risk"', $text);
        self::assertStringContainsString('sandadmin_http_errors_total{method="POST",route="high-risk",worker_pid="' . \Sandadmin\Infra\Observability\MetricsRegistry::resolveWorkerPid() . '"} 1', $text);        self::assertStringNotContainsString('password', $text);
    }

    private static function request(string $head): Request
    {
        return new Request($head . "\r\nHost: example.test\r\n\r\n");
    }
}
