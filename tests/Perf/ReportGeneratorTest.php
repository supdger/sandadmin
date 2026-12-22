<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\ReportGenerator;

final class ReportGeneratorTest extends TestCase
{
    public function testDryRunReportPassesAndContainsRequiredShape(): void
    {
        $report = ReportGenerator::build(ReportGenerator::dryRunBenchmark(), ReportGenerator::dryRunChaos(), 'pgsql', true);
        self::assertTrue($report['gate']['pass']);
        self::assertSame(1, $report['schema_version']);
        self::assertTrue($report['dry_run']);
        self::assertSame('pgsql', $report['environment']['db_type']);
        self::assertArrayHasKey('health_light', $report['benchmark']['scenarios']);
        self::assertArrayHasKey('memory_resident', $report['benchmark']['scenarios']);
        self::assertArrayHasKey('database_restart', $report['chaos']['drills']);
        self::assertArrayHasKey('redis_degradation', $report['chaos']['drills']);
        self::assertArrayHasKey('worker_restart', $report['chaos']['drills']);
    }

    public function testThresholdFailureIsReflectedInGateAndMarkdown(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $benchmark['scenarios']['health_light']['qps'] = 10.0;
        $report = ReportGenerator::build($benchmark, null, 'mysql84', false);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('health_light: qps', implode("\n", $report['gate']['failures']));

        $markdown = ReportGenerator::renderMarkdown($report);
        self::assertStringContainsString('目标 vs 实测', $markdown);
        self::assertStringContainsString('| health_light | qps | >= 100 | 10 | FAIL |', $markdown);
        self::assertStringContainsString('| 数据库 | mysql84 |', $markdown);
    }

    public function testMissingExpectedScenarioFailsClosed(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        unset($benchmark['scenarios']['smooth_reload']);
        $report = ReportGenerator::build($benchmark, null, 'pgsql', false);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('benchmark.smooth_reload: 场景缺失', implode("\n", $report['gate']['failures']));
    }

    public function testEmptyRawResultFailsClosed(): void
    {
        $report = ReportGenerator::build(['scenarios' => [], 'expected_scenarios' => ['health_light']], null, 'pgsql', false);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('没有任何场景结果', implode("\n", $report['gate']['failures']));
    }


    public function testRawDryRunIsLabeledEvenWhenCliFlagWasNotForwarded(): void
    {
        $report = ReportGenerator::build(ReportGenerator::dryRunBenchmark(), null, 'pgsql', false);
        self::assertTrue($report['dry_run']);
        self::assertSame('dry-run', $report['mode']);
    }

    public function testMemorySlopeAppearsInMarkdown(): void
    {
        $report = ReportGenerator::build(ReportGenerator::dryRunBenchmark(), null, 'pgsql', true);
        $markdown = ReportGenerator::renderMarkdown($report);
        self::assertStringContainsString('RSS 斜率：0 KiB/轮', $markdown);
        self::assertStringContainsString('dry-run', $markdown);
    }

    public function testWrongMetricTypeFailsClosed(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $benchmark['scenarios']['health_light']['qps'] = '200';
        $report = ReportGenerator::build($benchmark, null, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('benchmark.health_light.qps: 类型错误', implode("\n", $report['gate']['failures']));
    }

    public function testNonArrayScenarioAndDrillFailClosed(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $benchmark['scenarios']['auth_reads'] = 'broken';
        $chaos = ReportGenerator::dryRunChaos();
        $chaos['drills']['redis_degradation'] = 'broken';
        $report = ReportGenerator::build($benchmark, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        $failures = implode("\n", $report['gate']['failures']);
        self::assertStringContainsString('benchmark.auth_reads: 记录类型错误', $failures);
        self::assertStringContainsString('chaos.redis_degradation: 记录类型错误', $failures);
    }

    public function testEnvironmentMismatchFailsClosed(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $chaos = ReportGenerator::dryRunChaos();
        $chaos['environment']['worker_count'] = 3;
        $report = ReportGenerator::build($benchmark, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('environment.worker_count', implode("\n", $report['gate']['failures']));
    }

    public function testSecretsAreRedactedFromReportAndMarkdown(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $benchmark['error'] = 'db_url=pgsql://user:supersecret@127.0.0.1:5432/sand cookie sandadmin_session=0123456789abcdef0123456789abcdef password=supersecret';
        $benchmark['scenarios']['health_light']['qps'] = 1.0;
        $report = ReportGenerator::build($benchmark, null, 'pgsql', true);
        $encoded = json_encode($report, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('supersecret', $encoded);
        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $encoded);
        self::assertStringContainsString('<redacted>', $encoded);
        $markdown = ReportGenerator::renderMarkdown($report);
        self::assertStringNotContainsString('supersecret', $markdown);
    }
}
