<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Observability;

use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertStringContainsString('sandadmin_http_errors_total{method="POST",route="high-risk",worker_pid="' . MetricsRegistry::resolveWorkerPid() . '"} 1', $text);
        self::assertStringNotContainsString('password', $text);
        self::assertStringNotContainsString('sensitive_admin', $text);
    }

    #[DataProvider('highRiskPaths')]
    public function testHighRiskRoutesShareGroupLabel(string $path): void
    {
        $metrics = new HttpMetrics(new MetricsRegistry());
        $request = self::request('GET ' . $path . ' HTTP/1.1');

        self::assertSame('high-risk', $metrics->routeTemplate($request));
    }

    /** @return list<array{0: string}> */
    public static function highRiskPaths(): array
    {
        return [
            // 与 BusinessCatalog ToolTier::HighRisk 对齐（路径参数取具体值）
            ['/api/admin/v1/users/export'],
            ['/api/admin/v1/users/42/reset-password'],
            ['/api/admin/v1/users/42/roles'],
            ['/api/admin/v1/roles/7/permissions'],
            ['/api/admin/v1/roles/7/status'],
            // 既有认证与安全路径归组不得倒退
            ['/api/admin/v1/auth/mfa/verify'],
            ['/api/admin/v1/sudo/confirm'],
            ['/api/admin/v1/machine-tokens'],
            ['/api/admin/v1/signing-keys/issue'],
        ];
    }

    public function testUsersExportCollapsesIntoHighRiskSeries(): void
    {
        $registry = new MetricsRegistry();
        $metrics = new HttpMetrics($registry);
        $request = self::request('POST /api/admin/v1/users/export HTTP/1.1');
        $request->route = new Route(['POST'], '/api/admin/v1/users/export', static function (): void {
        });

        $metrics->observe($request, new Response(200), 0.01);
        $text = $registry->render();

        self::assertStringContainsString('route="high-risk"', $text);
        self::assertStringNotContainsString('users/export', $text);
        self::assertStringNotContainsString('sensitive_admin', $text);
    }

    public function testSeparateHighRiskRoutesAggregateIntoOneSeries(): void
    {
        $registry = new MetricsRegistry();
        $metrics = new HttpMetrics($registry);
        foreach (['/api/admin/v1/users/42/roles', '/api/admin/v1/signing-keys/issue'] as $path) {
            $metrics->observe(self::request('PUT ' . $path . ' HTTP/1.1'), new Response(200), 0.01);
        }
        $text = $registry->render();

        self::assertStringContainsString('sandadmin_http_requests_total{method="PUT",route="high-risk",status_class="2xx",worker_pid="' . MetricsRegistry::resolveWorkerPid() . '"} 2', $text);
        self::assertStringNotContainsString('signing-keys', $text);
        self::assertStringNotContainsString('/roles', $text);
        self::assertStringNotContainsString('sensitive_admin', $text);
    }

    private static function request(string $head): Request
    {
        return new Request($head . "\r\nHost: example.test\r\n\r\n");
    }
}
