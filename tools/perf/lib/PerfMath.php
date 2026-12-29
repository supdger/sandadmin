<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 压测数学与阈值判定：纯函数，供执行器、报告生成器和 PHPUnit 契约自测共用。 */
final class PerfMath
{
    /** @param list<float|int> $values */
    public static function percentile(array $values, float $quantile): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $index = (int) ceil($quantile * count($values)) - 1;
        $index = max(0, min(count($values) - 1, $index));

        return (float) $values[$index];
    }

    /**
     * 一元线性回归斜率。points 至少两点；x 相同返回 0，避免把采样时钟异常误报成泄漏。
     *
     * @param list<array{x:float|int,y:float|int}> $points
     */
    public static function linearSlope(array $points): float
    {
        $count = count($points);
        if ($count < 2) {
            return 0.0;
        }
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($points as $point) {
            $sumX += (float) $point['x'];
            $sumY += (float) $point['y'];
        }
        $meanX = $sumX / $count;
        $meanY = $sumY / $count;
        $numerator = 0.0;
        $denominator = 0.0;
        foreach ($points as $point) {
            $dx = (float) $point['x'] - $meanX;
            $numerator += $dx * ((float) $point['y'] - $meanY);
            $denominator += $dx * $dx;
        }
        if ($denominator <= 0.0) {
            return 0.0;
        }

        return $numerator / $denominator;
    }

    /**
     * 通用阈值判定。目标键用 min_/max_/equals_ 前缀，实际值从 metrics 中去掉前缀读取。
     *
     * @param array<string,int|float> $metrics
     * @param array<string,int|float> $targets
     * @return array{pass:bool,checks:list<array{name:string,target:string,actual:int|float,pass:bool}>,failures:list<string>}
     */
    public static function evaluateTargets(array $metrics, array $targets): array
    {
        $checks = [];
        $failures = [];
        foreach ($targets as $targetKey => $target) {
            $pass = false;
            $operator = '';
            $metricKey = '';
            if (str_starts_with($targetKey, 'min_')) {
                $operator = '>=';
                $metricKey = substr($targetKey, 4);
                $actual = $metrics[$metricKey] ?? 0;
                $pass = $actual >= $target;
            } elseif (str_starts_with($targetKey, 'max_')) {
                $operator = '<=';
                $metricKey = substr($targetKey, 4);
                $actual = $metrics[$metricKey] ?? PHP_INT_MAX;
                $pass = $actual <= $target;
            } elseif (str_starts_with($targetKey, 'equals_')) {
                $operator = '=';
                $metricKey = substr($targetKey, 7);
                $actual = $metrics[$metricKey] ?? null;
                $pass = $actual === $target;
            } else {
                $metricKey = $targetKey;
                $actual = $metrics[$metricKey] ?? 0;
                $failures[] = '未知阈值前缀：' . $targetKey;
                $checks[] = ['name' => $metricKey, 'target' => 'unknown', 'actual' => is_numeric($actual) ? $actual : 0, 'pass' => false];
                continue;
            }
            $checks[] = ['name' => $metricKey, 'target' => $operator . ' ' . $target, 'actual' => is_numeric($actual) ? $actual : 0, 'pass' => $pass];
            if (!$pass) {
                $failures[] = $metricKey . ' 实测 ' . (is_numeric($actual) ? (string) $actual : 'missing') . '，目标 ' . $operator . ' ' . $target;
            }
        }

        return ['pass' => $failures === [], 'checks' => $checks, 'failures' => $failures];
    }
}
