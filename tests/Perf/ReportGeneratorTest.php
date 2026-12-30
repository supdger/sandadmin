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

    public function testMissingChaosRecoveryEvidenceFailsClosed(): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        unset($chaos['drills']['database_restart']['recovery_ms']);
        unset($chaos['drills']['database_restart']['before']);
        unset($chaos['drills']['database_restart']['after']);
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertFalse($report['chaos']['drills']['database_restart']['pass']);
        $failures = implode("\n", $report['gate']['failures']);
        self::assertStringContainsString('chaos.database_restart.recovery_ms', $failures);
        self::assertStringContainsString('chaos.database_restart.before', $failures);
        self::assertStringContainsString('chaos.database_restart.after', $failures);
    }

    public function testIsolationIdentityMismatchFailsClosed(): void
    {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $chaos = ReportGenerator::dryRunChaos();
        $chaos['environment']['isolation_instance'] = 'other-instance';
        $report = ReportGenerator::build($benchmark, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertFalse($report['chaos']['drills']['database_restart']['pass']);
        $failures = implode("\n", $report['gate']['failures']);
        self::assertStringContainsString('environment.isolation_instance', $failures);
        self::assertStringContainsString('isolation_instance: 与汇总环境隔离实例身份不一致', $failures);
    }

    public function testMissingDrillIsolationIdentityFailsClosed(): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        unset($chaos['drills']['worker_restart']['isolation_instance']);
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('chaos.worker_restart.isolation_instance', implode("\n", $report['gate']['failures']));
    }

    public function testUnsuccessfulRecoveryProbeCannotPassEvenWhenFlagIsTrue(): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        $chaos['drills']['database_restart']['pass'] = true;
        $chaos['drills']['database_restart']['after'] = [[
            'operation' => 'after_probe',
            'ok' => false,
            'status' => 500,
            'latency_ms' => 1.0,
            'error' => 'still broken',
        ]];
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertFalse($report['chaos']['drills']['database_restart']['pass']);
        self::assertStringContainsString('恢复后最后一次探测未证明恢复成功', implode("\n", $report['gate']['failures']));
    }

    public function testMissingRecoveryMarkerEvidenceFailsClosed(): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        unset($chaos['drills']['worker_restart']['recovery_marker_retained']);
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('recovery_marker_retained: 恢复标记证据缺失', implode("\n", $report['gate']['failures']));
    }

    public function testRedisFaultSamplesAreRecomputedAndConflictsFailClosed(): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        $chaos['drills']['redis_degradation']['live_during_fault'] = false;
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('live_during_fault: 汇总值与故障期原始样本复算冲突', implode("\n", $report['gate']['failures']));

        $chaos = ReportGenerator::dryRunChaos();
        $chaos['drills']['redis_degradation']['degraded_samples'][0]['live_body_status'] = 'broken';
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        $failures = implode("\n", $report['gate']['failures']);
        self::assertStringContainsString('live_during_fault: 汇总值与故障期原始样本复算冲突', $failures);
        self::assertStringContainsString('degraded_samples: 原始样本未证明故障期间持续存活', $failures);
    }

    public function testMissingRedisFaultSamplesFailClosed(): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        unset($chaos['drills']['redis_degradation']['degraded_samples']);
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);
        self::assertFalse($report['gate']['pass']);
        self::assertStringContainsString('degraded_samples: 故障期原始样本缺失', implode("\n", $report['gate']['failures']));
    }

    /** @return iterable<string,array{string,string,mixed}> 第三项为 null 表示删除该字段。 */
    public static function brokenChaosEvidence(): iterable
    {
        yield 'db zero successes' => ['database_restart', 'consecutive_successes', 0];
        yield 'db two successes' => ['database_restart', 'consecutive_successes', 2];
        yield 'db string successes' => ['database_restart', 'consecutive_successes', '3'];
        yield 'db missing successes' => ['database_restart', 'consecutive_successes', null];
        yield 'db server errors' => ['database_restart', 'server_errors', 1];
        yield 'db nothing killed' => ['database_restart', 'killed_connections', 0];
        yield 'db action failed' => ['database_restart', 'action_exit_code', 1];
        yield 'db unknown action' => ['database_restart', 'action', 'not_injected'];
        yield 'db too few probes' => ['database_restart', 'after', [['ok' => true, 'status' => 200]]];
        yield 'redis not degraded' => ['redis_degradation', 'degraded_ready_observed', false];
        yield 'redis missing degraded' => ['redis_degradation', 'degraded_ready_observed', null];
        yield 'redis live lost' => ['redis_degradation', 'live_during_fault', false];
        yield 'redis uncontrolled 5xx' => ['redis_degradation', 'controlled_5xx_only', false];
        yield 'redis stop failed' => ['redis_degradation', 'down_exit_code', 1];
        yield 'redis start failed' => ['redis_degradation', 'up_exit_code', 1];
        yield 'worker no new pid' => ['worker_restart', 'new_worker_pid', null];
        yield 'worker same pid' => ['worker_restart', 'new_worker_pid', 12344];
        yield 'worker state differs' => ['worker_restart', 'state_consistent', false];
        yield 'worker zero successes' => ['worker_restart', 'consecutive_successes', 0];
        yield 'recorded errors' => ['worker_restart', 'errors', ['boom']];
        yield 'marker retained' => ['redis_degradation', 'recovery_marker_retained', true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenChaosEvidence')]
    public function testChaosEvidenceIsRecomputedDespitePassFlag(string $drill, string $key, mixed $value): void
    {
        $chaos = ReportGenerator::dryRunChaos();
        self::assertTrue(ReportGenerator::build(null, $chaos, 'pgsql', true)['gate']['pass']);
        if ($value === null) {
            unset($chaos['drills'][$drill][$key]);
        } else {
            $chaos['drills'][$drill][$key] = $value;
        }
        $report = ReportGenerator::build(null, $chaos, 'pgsql', true);

        self::assertFalse($report['gate']['pass']);
        self::assertFalse($report['chaos']['drills'][$drill]['pass']);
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
