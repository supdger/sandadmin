<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Observability;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\MetricsController;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Infra\Runtime\WorkerRecycleHistory;
use support\Request;

final class MetricsControllerTest extends TestCase
{
    public function testExportsPrometheusTextWithoutIdentityLabels(): void
    {
        $registry = new MetricsRegistry();
        $registry->increment('sandadmin_http_requests_total', ['method' => 'GET', 'route' => '/health/live', 'status_class' => '2xx']);
        $response = (new MetricsController($registry, 'test-token'))->index(new Request("GET /health/metrics HTTP/1.1\r\nHost: example.test\r\nAuthorization: Bearer test-token\r\n\r\n"));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $response->getHeader('Content-Type'));
        $body = (string) $response->rawBody();
        self::assertStringContainsString('sandadmin_http_requests_total{method="GET",route="/health/live",status_class="2xx"} 1', $body);
        self::assertStringContainsString('sandadmin_worker_memory_bytes', $body);
        self::assertStringNotContainsString('tenant_id', $body);
        self::assertStringNotContainsString('user_id', $body);
    }

    public function testExportsPersistentWorkerRecycleTotals(): void
    {
        $file = sys_get_temp_dir() . '/sandadmin-recycle-' . bin2hex(random_bytes(6)) . '.json';
        try {
            $history = new WorkerRecycleHistory($file);
            $history->note('memory_watermark');
            $response = (new MetricsController(new MetricsRegistry(), 'test-token', $history))->index(new Request("GET /health/metrics HTTP/1.1\r\nHost: example.test\r\nAuthorization: Bearer test-token\r\n\r\n"));

            self::assertStringContainsString('sandadmin_worker_recycle_total{reason="memory_watermark"} 1', (string) $response->rawBody());
        } finally {
            @unlink($file);
        }
    }

    public function testEmptyTokenClosesMetricsEndpoint(): void
    {
        $response = (new MetricsController(new MetricsRegistry(), ''))->index(new Request("GET /health/metrics HTTP/1.1\r\nHost: example.test\r\n\r\n"));

        self::assertSame(403, $response->getStatusCode());
    }

    public function testRejectsWrongBearerToken(): void
    {
        $response = (new MetricsController(new MetricsRegistry(), 'test-token'))->index(new Request("GET /health/metrics HTTP/1.1\r\nHost: example.test\r\nAuthorization: Bearer wrong\r\n\r\n"));

        self::assertSame(403, $response->getStatusCode());
    }
}
