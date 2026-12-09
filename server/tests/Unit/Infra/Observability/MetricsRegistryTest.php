<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Observability;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Observability\CacheMetrics;
use Sandadmin\Infra\Observability\MetricsRegistry;

final class MetricsRegistryTest extends TestCase
{
    public function testRendersPrometheusCounterGaugeAndHistogram(): void
    {
        $registry = new MetricsRegistry();
        $registry->increment('sandadmin_http_requests_total', ['method' => 'GET', 'route' => '/health/live', 'status_class' => '2xx']);
        $registry->observe('sandadmin_http_request_duration_seconds', 0.03, [0.01, 0.05, 0.1], ['route' => '/health/live']);
        $registry->setGauge('sandadmin_worker_memory_bytes', ['worker_pid' => '123'], 1024.0);

        $text = $registry->render();

        self::assertStringContainsString('# TYPE sandadmin_http_requests_total counter', $text);
        self::assertStringContainsString('sandadmin_http_requests_total{method="GET",route="/health/live",status_class="2xx"} 1', $text);
        self::assertStringContainsString('sandadmin_http_request_duration_seconds_bucket{le="0.01",route="/health/live"} 0', $text);
        self::assertStringContainsString('sandadmin_http_request_duration_seconds_bucket{le="0.05",route="/health/live"} 1', $text);
        self::assertStringContainsString('sandadmin_http_request_duration_seconds_bucket{le="+Inf",route="/health/live"} 1', $text);
        $first = strpos($text, 'sandadmin_http_request_duration_seconds_bucket{le="0.01",route="/health/live"}');
        $middle = strpos($text, 'sandadmin_http_request_duration_seconds_bucket{le="0.05",route="/health/live"}');
        $last = strpos($text, 'sandadmin_http_request_duration_seconds_bucket{le="+Inf",route="/health/live"}');
        self::assertIsInt($first);
        self::assertIsInt($middle);
        self::assertIsInt($last);
        self::assertLessThan($middle, $first);
        self::assertLessThan($last, $middle);
        self::assertStringContainsString('sandadmin_worker_memory_bytes{worker_pid="123"} 1024', $text);
        self::assertStringEndsWith("\n", $text);
    }

    public function testMetricFamiliesAreNotSplitByInsertionOrder(): void
    {
        $registry = new MetricsRegistry();
        $registry->observe('sandadmin_http_request_duration_seconds', 0.01, [0.05], ['route' => '/health/live']);
        $registry->observe('sandadmin_db_query_duration_seconds', 0.01, [0.05], ['driver' => 'pgsql']);
        $registry->observe('sandadmin_http_request_duration_seconds', 0.01, [0.05], ['route' => '/health/ready']);

        $text = $registry->render();
        $firstHttp = strpos($text, 'sandadmin_http_request_duration_seconds_bucket');
        $lastHttp = strrpos($text, 'sandadmin_http_request_duration_seconds_bucket');
        $firstDatabase = strpos($text, 'sandadmin_db_query_duration_seconds_bucket');

        self::assertIsInt($firstHttp);
        self::assertIsInt($lastHttp);
        self::assertIsInt($firstDatabase);
        self::assertFalse($firstDatabase > $firstHttp && $firstDatabase < $lastHttp);
    }

    public function testRejectsIdentityAndTenantLabels(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MetricsRegistry())->increment('sandadmin_http_requests_total', ['tenant_id' => '7']);
    }

    public function testCacheHitRatioUsesStoreAndWorkerLabels(): void
    {
        $registry = new MetricsRegistry();
        $cache = new CacheMetrics($registry);
        $cache->noteLookup('plugin_manifest', false);
        $cache->noteLookup('plugin_manifest', true);

        $text = $registry->render();

        self::assertStringContainsString('sandadmin_cache_hits_total{store="plugin_manifest",worker_pid="' . MetricsRegistry::resolveWorkerPid() . '"} 1', $text);
        self::assertStringContainsString('sandadmin_cache_misses_total{store="plugin_manifest",worker_pid="' . MetricsRegistry::resolveWorkerPid() . '"} 1', $text);
        self::assertStringContainsString('sandadmin_cache_hit_ratio{store="plugin_manifest",worker_pid="' . MetricsRegistry::resolveWorkerPid() . '"} 0.5', $text);
    }
}
