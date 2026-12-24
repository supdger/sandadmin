<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;

final class ScriptArgumentsTest extends TestCase
{
    public function testBenchmarkHelpAndSelfTestPass(): void
    {
        $root = perfRepoRoot();
        $help = perfRunCommand(['bash', $root . '/tools/perf/run-benchmark.sh', '--help']);
        self::assertSame(0, $help['code']);
        self::assertStringContainsString('场景 A', $help['output']);
        self::assertStringContainsString('8791', $help['output']);

        $before = glob(sys_get_temp_dir() . '/sand-perf-bench-selftest.*') ?: [];
        $selfTest = perfRunCommand(['bash', $root . '/tools/perf/run-benchmark.sh', '--self-test', '--db-type=mysql84']);
        $after = glob(sys_get_temp_dir() . '/sand-perf-bench-selftest.*') ?: [];
        self::assertSame(0, $selfTest['code'], $selfTest['output']);
        self::assertStringContainsString('PASS', $selfTest['output']);
        self::assertSame([], array_values(array_diff($after, $before)));
    }

    public function testChaosHelpAndSelfTestPass(): void
    {
        $root = perfRepoRoot();
        $help = perfRunCommand(['bash', $root . '/tools/perf/run-chaos.sh', '--help']);
        self::assertSame(0, $help['code']);
        self::assertStringContainsString('数据库连接瞬断', $help['output']);
        self::assertStringContainsString('Redis', $help['output']);

        $before = glob(sys_get_temp_dir() . '/sand-perf-chaos-selftest.*') ?: [];
        $selfTest = perfRunCommand(['bash', $root . '/tools/perf/run-chaos.sh', '--self-test']);
        $after = glob(sys_get_temp_dir() . '/sand-perf-chaos-selftest.*') ?: [];
        self::assertSame(0, $selfTest['code'], $selfTest['output']);
        self::assertStringContainsString('PASS', $selfTest['output']);
        self::assertSame([], array_values(array_diff($after, $before)));
    }

    public function testWrapperRejectsUnknownArgumentAndBadDatabaseType(): void
    {
        $root = perfRepoRoot();
        $unknown = perfRunCommand(['bash', $root . '/tools/perf/run-benchmark.sh', '--not-a-real-arg']);
        self::assertSame(2, $unknown['code']);
        self::assertStringContainsString('未知或不支持的参数', $unknown['output']);

        $badDb = perfRunCommand(['bash', $root . '/tools/perf/run-chaos.sh', '--self-test', '--db-type=mysql80']);
        self::assertSame(2, $badDb['code']);
        self::assertStringContainsString('pgsql|mysql84', $badDb['output']);

        $secretArg = perfRunCommand(['bash', $root . '/tools/perf/run-benchmark.sh', '--self-test', '--password=secret']);
        self::assertSame(2, $secretArg['code']);
        self::assertStringContainsString('未知或不支持的参数', $secretArg['output']);
        self::assertStringNotContainsString('secret', $secretArg['output']);

        $chaosSecretArg = perfRunCommand(['bash', $root . '/tools/perf/run-chaos.sh', '--self-test', '--session-cookie=secret']);
        self::assertSame(2, $chaosSecretArg['code']);
        self::assertStringNotContainsString('secret', $chaosSecretArg['output']);

        $directSecret = perfRunCommand([
            PHP_BINARY,
            $root . '/tools/perf/bench-orchestrator.php',
            '--output=' . sys_get_temp_dir(),
            '--dry-run',
            '--db-url=pgsql://example.invalid/db',
        ]);
        self::assertSame(2, $directSecret['code']);
        self::assertStringContainsString('SAND_PERF_DB_URL', $directSecret['output']);
    }

    public function testOrchestratorRejectsBadThresholdAndBadModeCombination(): void
    {
        $root = perfRepoRoot();
        $badThreshold = perfRunCommand([
            PHP_BINARY,
            $root . '/tools/perf/bench-orchestrator.php',
            '--output=' . sys_get_temp_dir(),
            '--dry-run',
            '--threshold=health_light.qps=100',
        ]);
        self::assertSame(2, $badThreshold['code']);
        self::assertStringContainsString('阈值参数格式非法', $badThreshold['output']);

        $badMode = perfRunCommand([
            PHP_BINARY,
            $root . '/tools/perf/chaos-orchestrator.php',
            '--output=' . sys_get_temp_dir(),
            '--dry-run',
            '--quick',
            '--full',
        ]);
        self::assertSame(2, $badMode['code']);
        self::assertStringContainsString('只能选择一个', $badMode['output']);

        $badVersion = perfRunCommand([
            PHP_BINARY,
            $root . '/tools/perf/bench-orchestrator.php',
            '--output=' . sys_get_temp_dir(),
            '--dry-run',
            '--db-type=pgsql',
            '--db-version=16',
        ]);
        self::assertSame(2, $badVersion['code']);
        self::assertStringContainsString('15|17', $badVersion['output']);
    }

    public function testInvalidRerunArchivesExistingAuditArtifacts(): void
    {
        $root = perfRepoRoot();
        $output = sys_get_temp_dir() . '/sand-perf-audit-' . bin2hex(random_bytes(4));
        mkdir($output, 0775, true);
        try {
            file_put_contents($output . '/benchmark-result.json', '{"previous":"benchmark"}');
            file_put_contents($output . '/chaos-result.json', '{"previous":"chaos"}');
            file_put_contents($output . '/report.json', '{"previous":"report"}');

            $benchmark = perfRunCommand(['bash', $root . '/tools/perf/run-benchmark.sh', '--output=' . $output, '--quick', '--full']);
            self::assertSame(2, $benchmark['code']);
            self::assertFileDoesNotExist($output . '/benchmark-result.json');
            self::assertFileDoesNotExist($output . '/report.json');
            $benchmarkArchives = glob($output . '/rejected-*/previous/benchmark-result.json') ?: [];
            self::assertCount(1, $benchmarkArchives);
            self::assertSame('{"previous":"benchmark"}', file_get_contents($benchmarkArchives[0]));

            $chaos = perfRunCommand(['bash', $root . '/tools/perf/run-chaos.sh', '--output=' . $output, '--quick', '--full']);
            self::assertSame(2, $chaos['code']);
            self::assertFileDoesNotExist($output . '/chaos-result.json');
            $chaosArchives = glob($output . '/rejected-*/previous/chaos-result.json') ?: [];
            self::assertCount(1, $chaosArchives);
            self::assertSame('{"previous":"chaos"}', file_get_contents($chaosArchives[0]));
        } finally {
            perfRemoveTree($output);
        }
    }

    public function testMalformedCounterpartDoesNotDiscardNewMeasurement(): void
    {
        $root = perfRepoRoot();
        $output = sys_get_temp_dir() . '/sand-perf-corrupt-' . bin2hex(random_bytes(4));
        mkdir($output, 0775, true);
        try {
            file_put_contents($output . '/chaos-result.json', 'not-json');
            $benchmark = perfRunCommand(['bash', $root . '/tools/perf/run-benchmark.sh', '--output=' . $output, '--dry-run', '--quick']);
            self::assertSame(0, $benchmark['code'], $benchmark['output']);
            self::assertStringContainsString('不合并', $benchmark['output']);
            self::assertFileDoesNotExist($output . '/chaos-result.json');
            $corruptArchives = glob($output . '/corrupt-*/chaos-result.json') ?: [];
            self::assertCount(1, $corruptArchives);
            self::assertSame('not-json', file_get_contents($corruptArchives[0]));
            self::assertFileExists($output . '/benchmark-result.json');
            self::assertFileExists($output . '/report.json');
            $regenerate = perfRunCommand([PHP_BINARY, $root . '/tools/perf/generate-report.php', '--input=' . $output]);
            self::assertSame(0, $regenerate['code'], $regenerate['output']);
            $report = json_decode((string) file_get_contents($output . '/report.json'), true);
            self::assertIsArray($report);
            self::assertSame([], $report['chaos']['drills'] ?? null);
        } finally {
            perfRemoveTree($output);
        }
    }

    public function testGenerateReportCliDryRunAndEmptyInputValidation(): void
    {
        $root = perfRepoRoot();
        $selfTest = perfRunCommand([PHP_BINARY, $root . '/tools/perf/generate-report.php', '--self-test']);
        self::assertSame(0, $selfTest['code'], $selfTest['output']);
        self::assertStringContainsString('PASS', $selfTest['output']);

        $empty = sys_get_temp_dir() . '/sand-perf-empty-' . bin2hex(random_bytes(4));
        mkdir($empty, 0775, true);
        try {
            $missing = perfRunCommand([PHP_BINARY, $root . '/tools/perf/generate-report.php', '--input=' . $empty]);
            self::assertSame(2, $missing['code']);
            self::assertStringContainsString('benchmark-result.json', $missing['output']);
        } finally {
            perfRemoveTree($empty);
        }
    }

    public function testHttpLoadHelpIsAvailable(): void
    {
        $root = perfRepoRoot();
        $help = perfRunCommand([PHP_BINARY, $root . '/tools/perf/http-load.php', '--help']);
        self::assertSame(0, $help['code']);
        self::assertStringContainsString('--plan=计划.json', $help['output']);
    }

    public function testCorruptRawRecordNeverPasses(): void
    {
        $root = perfRepoRoot();
        $dir = sys_get_temp_dir() . '/sand-perf-damaged-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        try {
            file_put_contents($dir . '/benchmark-result.json', 'not-json');
            $corrupt = perfRunCommand([PHP_BINARY, $root . '/tools/perf/generate-report.php', '--input=' . $dir]);
            self::assertSame(2, $corrupt['code']);
            self::assertFileDoesNotExist($dir . '/report.json');

        } finally {
            perfRemoveTree($dir);
        }
    }

    public function testTypeDamagedRawRecordReturnsFailureGate(): void
    {
        $root = perfRepoRoot();
        $dir = sys_get_temp_dir() . '/sand-perf-type-damaged-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        try {
            $dry = perfRunCommand([PHP_BINARY, $root . '/tools/perf/bench-orchestrator.php', '--output=' . $dir, '--dry-run']);
            self::assertSame(0, $dry['code'], $dry['output']);
            $benchmark = json_decode((string) file_get_contents($dir . '/benchmark-result.json'), true);
            self::assertIsArray($benchmark);
            $benchmark['scenarios']['health_light']['qps'] = '200';
            file_put_contents($dir . '/benchmark-result.json', json_encode($benchmark, JSON_UNESCAPED_SLASHES));
            $reportRun = perfRunCommand([PHP_BINARY, $root . '/tools/perf/generate-report.php', '--input=' . $dir]);
            self::assertSame(1, $reportRun['code'], $reportRun['output']);
            $report = json_decode((string) file_get_contents($dir . '/report.json'), true);
            self::assertIsArray($report);
            self::assertFalse($report['gate']['pass']);
            self::assertStringContainsString('类型错误', implode("\n", $report['gate']['failures']));
        } finally {
            perfRemoveTree($dir);
        }
    }
}
