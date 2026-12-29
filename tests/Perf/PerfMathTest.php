<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf\Tests;

require_once __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use SandadminPerf\PerfMath;

final class PerfMathTest extends TestCase
{
    public function testLinearSlopeMeasuresGrowthPerRound(): void
    {
        $slope = PerfMath::linearSlope([
            ['x' => 0, 'y' => 100],
            ['x' => 1, 'y' => 110],
            ['x' => 2, 'y' => 120],
            ['x' => 3, 'y' => 130],
        ]);
        self::assertEqualsWithDelta(10.0, $slope, 0.0001);
    }

    public function testLinearSlopeIsZeroForFlatAndSinglePointSeries(): void
    {
        self::assertSame(0.0, PerfMath::linearSlope([['x' => 0, 'y' => 100]]));
        self::assertEqualsWithDelta(0.0, PerfMath::linearSlope([
            ['x' => 0, 'y' => 100],
            ['x' => 1, 'y' => 100],
            ['x' => 2, 'y' => 100],
        ]), 0.0001);
    }

    public function testPercentileUsesNearestRank(): void
    {
        self::assertSame(2.0, PerfMath::percentile([3.0, 1.0, 2.0], 0.5));
        self::assertSame(3.0, PerfMath::percentile([3.0, 1.0, 2.0], 0.99));
        self::assertSame(0.0, PerfMath::percentile([], 0.99));
    }

    public function testEvaluateTargetsPassAndFail(): void
    {
        $pass = PerfMath::evaluateTargets(
            ['qps' => 120.0, 'p99_ms' => 20.0, 'error_rate' => 0.0],
            ['min_qps' => 100, 'max_p99_ms' => 50, 'max_error_rate' => 0],
        );
        self::assertTrue($pass['pass']);
        self::assertCount(3, $pass['checks']);

        $fail = PerfMath::evaluateTargets(
            ['qps' => 80.0, 'p99_ms' => 70.0, 'error_rate' => 0.01],
            ['min_qps' => 100, 'max_p99_ms' => 50, 'max_error_rate' => 0],
        );
        self::assertFalse($fail['pass']);
        self::assertCount(3, $fail['failures']);
        self::assertStringContainsString('qps', $fail['failures'][0]);
    }

    public function testEvaluateTargetsRejectsUnknownPrefix(): void
    {
        $result = PerfMath::evaluateTargets(['qps' => 100], ['qps' => 100]);
        self::assertFalse($result['pass']);
        self::assertStringContainsString('未知阈值前缀', $result['failures'][0]);
    }
}
