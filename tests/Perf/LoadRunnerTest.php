<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\LoadRunner;

final class LoadRunnerTest extends TestCase
{
    public function testSummarizeSamplesComputesLatencyErrorsAndOperations(): void
    {
        $summary = LoadRunner::summarizeSamples([
            ['operation' => 'ok', 'ok' => true, 'status' => 200, 'latency_ms' => 1.0, 'error' => ''],
            ['operation' => 'ok', 'ok' => true, 'status' => 200, 'latency_ms' => 3.0, 'error' => ''],
            ['operation' => 'bad', 'ok' => false, 'status' => 500, 'latency_ms' => 5.0, 'error' => ''],
            ['operation' => 'down', 'ok' => false, 'status' => 0, 'latency_ms' => 7.0, 'error' => 'connect failed'],
        ], 2.0);

        self::assertSame(4, $summary['requests']);
        self::assertSame(2, $summary['errors']);
        self::assertSame(1, $summary['server_errors']);
        self::assertSame(1, $summary['transport_errors']);
        self::assertSame(2.0, $summary['qps']);
        self::assertSame(7.0, $summary['p95_ms']);
        self::assertSame(7.0, $summary['max_ms']);
        self::assertSame(2, $summary['operations']['ok']['requests']);
        self::assertSame(1, $summary['operations']['bad']['server_errors']);
    }

    public function testRunForksWorkersAndCleansTemporarySampleFiles(): void
    {
        $before = glob(sys_get_temp_dir() . '/sand-perf-load-*') ?: [];
        $result = LoadRunner::run('unit_closure', 2, 1, static function (): array {
            usleep(1000);
            return [[
                'operation' => 'synthetic',
                'ok' => true,
                'status' => 200,
                'latency_ms' => 1.0,
                'error' => '',
            ]];
        }, 0);
        $after = glob(sys_get_temp_dir() . '/sand-perf-load-*') ?: [];

        self::assertSame([], $result['worker_errors']);
        self::assertSame(2, $result['workers']);
        self::assertGreaterThan(0, $result['requests']);
        self::assertSame(0, $result['errors']);
        self::assertSame([], array_values(array_diff($after, $before)));
    }
    public function testRunCanThrottleGlobalIterationsAcrossWorkers(): void
    {
        $before = glob(sys_get_temp_dir() . '/sand-perf-throttle-*') ?: [];
        $result = LoadRunner::run('unit_throttle', 2, 1, static function (): array {
            return [[
                'operation' => 'throttled',
                'ok' => true,
                'status' => 200,
                'latency_ms' => 1.0,
                'error' => '',
            ]];
        }, 0, 2.0);
        $after = glob(sys_get_temp_dir() . '/sand-perf-throttle-*') ?: [];

        self::assertSame([], $result['worker_errors']);
        self::assertGreaterThan(0, $result['requests']);
        self::assertLessThanOrEqual(4, $result['requests']);
        self::assertSame([], array_values(array_diff($after, $before)));
    }
}
