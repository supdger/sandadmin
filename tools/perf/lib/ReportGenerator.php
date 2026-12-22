<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 统一基准报告：读取压测/故障演练原始 JSON，做阈值门禁并输出 JSON + Markdown。 */
final class ReportGenerator
{
    /** @var array<string,array<string,int|float>> */
    public const DEFAULT_TARGETS = [
        'health_light' => ['min_qps' => 100, 'max_p99_ms' => 50, 'max_error_rate' => 0],
        'auth_login' => ['min_qps' => 0.05, 'max_p99_ms' => 2000, 'max_error_rate' => 0],
        'auth_reads' => ['min_qps' => 50, 'max_p99_ms' => 150, 'max_error_rate' => 0],
        'smooth_reload' => ['max_error_rate' => 0, 'max_transport_errors' => 0, 'max_server_errors' => 0, 'equals_workers_replaced' => 1],
        'memory_resident' => ['max_memory_slope_kib_per_round' => 64, 'max_error_rate' => 0],
    ];

    /**
     * @param array<string,mixed>|null $benchmark
     * @param array<string,mixed>|null $chaos
     * @return array<string,mixed>
     */
    public static function build(?array $benchmark, ?array $chaos, string $dbType, bool $dryRun): array
    {
        foreach ([$benchmark, $chaos] as $modeRow) {
            if (is_array($modeRow) && ($modeRow['mode'] ?? null) === 'dry-run') {
                $dryRun = true;
            }
        }
        $environment = [];
        foreach ([$benchmark, $chaos] as $raw) {
            if (is_array($raw) && is_array($raw['environment'] ?? null)) {
                $environment = array_merge($environment, $raw['environment']);
            }
        }
        $environment['db_type'] = $dbType;
        $environment['php_cli'] = PHP_VERSION;
        $environment['os'] = PHP_OS_FAMILY . ' ' . php_uname('r');
        $environment['machine'] = php_uname('m');
        $environment['generated_host_pid'] = getmypid();

        $scenarioRows = [];
        $failures = [];
        if (is_array($benchmark)) {
            $scenarios = is_array($benchmark['scenarios'] ?? null) ? $benchmark['scenarios'] : [];
            if ($scenarios === []) {
                $failures[] = 'benchmark: 没有任何场景结果';
            }
            if (is_string($benchmark['error'] ?? null)) {
                $failures[] = 'benchmark: ' . $benchmark['error'];
            }
            foreach (($benchmark['expected_scenarios'] ?? []) as $expectedScenario) {
                if (is_string($expectedScenario) && !array_key_exists($expectedScenario, $scenarios)) {
                    $failures[] = 'benchmark.' . $expectedScenario . ': 场景缺失';
                }
            }
            $configuredTargets = is_array($benchmark['thresholds'] ?? null) ? $benchmark['thresholds'] : [];
            foreach ($scenarios as $name => $metrics) {
                if (!is_array($metrics)) {
                    continue;
                }
                $targets = self::DEFAULT_TARGETS[$name] ?? [];
                if (is_array($configuredTargets[$name] ?? null)) {
                    $targets = array_merge($targets, $configuredTargets[$name]);
                }
                $evaluation = PerfMath::evaluateTargets(self::numericMetrics($metrics), $targets);
                $row = [
                    'name' => (string) $name,
                    'metrics' => $metrics,
                    'targets' => $targets,
                    'checks' => $evaluation['checks'],
                    'pass' => $evaluation['pass'],
                    'failures' => $evaluation['failures'],
                ];
                $scenarioRows[(string) $name] = $row;
                foreach ($evaluation['failures'] as $failure) {
                    $failures[] = $name . ': ' . $failure;
                }
            }
        }

        $drillRows = [];
        if (is_array($chaos)) {
            $rawDrills = is_array($chaos['drills'] ?? null) ? $chaos['drills'] : [];
            if ($rawDrills === []) {
                $failures[] = 'chaos: 没有任何演练结果';
            }
            if (is_string($chaos['error'] ?? null)) {
                $failures[] = 'chaos: ' . $chaos['error'];
            }
            foreach (($chaos['expected_drills'] ?? []) as $expectedDrill) {
                if (is_string($expectedDrill) && !array_key_exists($expectedDrill, $rawDrills)) {
                    $failures[] = 'chaos.' . $expectedDrill . ': 演练缺失';
                }
            }
            foreach ($rawDrills as $name => $drill) {
                if (!is_array($drill)) {
                    continue;
                }
                $pass = ($drill['pass'] ?? false) === true;
                $drillRows[(string) $name] = [
                    'name' => (string) $name,
                    'pass' => $pass,
                    'summary' => $drill,
                ];
                if (!$pass) {
                    $failures[] = 'chaos.' . $name . ': FAIL';
                }
            }
        }

        return [
            'schema_version' => 1,
            'generated_at' => gmdate('c'),
            'mode' => $dryRun ? 'dry-run' : (string) ($benchmark['mode'] ?? $chaos['mode'] ?? 'measured'),
            'dry_run' => $dryRun,
            'environment' => $environment,
            'benchmark' => ['scenarios' => $scenarioRows],
            'chaos' => ['drills' => $drillRows],
            'gate' => [
                'pass' => $failures === [],
                'failures' => $failures,
                'executed_benchmark_scenarios' => count($scenarioRows),
                'executed_chaos_drills' => count($drillRows),
            ],
        ];
    }

    /** @param array<string,mixed> $report */
    public static function renderMarkdown(array $report): string
    {
        $environment = is_array($report['environment'] ?? null) ? $report['environment'] : [];
        $gate = is_array($report['gate'] ?? null) ? $report['gate'] : [];
        $lines = [
            '# SandAdmin 1.x 压测与故障演练基准报告',
            '',
            '> 本报告由 `tools/perf/generate-report.php` 生成。数值只代表报告内写明的环境，不能直接外推生产容量。',
            '',
            '## 结论',
            '',
            '- 门禁：**' . (($gate['pass'] ?? false) === true ? 'PASS' : 'FAIL') . '**',
            '- 模式：' . self::escape((string) ($report['mode'] ?? 'unknown')),
            '- 生成时间（UTC）：' . self::escape((string) ($report['generated_at'] ?? 'unknown')),
        ];
        foreach (($gate['failures'] ?? []) as $failure) {
            $lines[] = '- 失败：' . self::escape((string) $failure);
        }
        $lines[] = '';
        $lines[] = '## 环境';
        $lines[] = '';
        $lines[] = '| 项目 | 值 |';
        $lines[] = '| --- | --- |';
        foreach (['db_type' => '数据库', 'db_version' => '数据库版本', 'base_url' => '服务地址', 'port' => '端口', 'php_cli' => 'PHP CLI', 'os' => '操作系统', 'machine' => '机器架构', 'cpu_cores' => 'CPU 核数', 'memory_mib' => '内存 MiB', 'worker_count' => 'Worker 数'] as $key => $label) {
            if (array_key_exists($key, $environment)) {
                $lines[] = '| ' . $label . ' | ' . self::escape((string) $environment[$key]) . ' |';
            }
        }
        $lines[] = '';
        $lines[] = '## 压测场景：目标 vs 实测';
        $lines[] = '';
        $scenarios = $report['benchmark']['scenarios'] ?? [];
        if (!is_array($scenarios) || $scenarios === []) {
            $lines[] = '本轮没有压测场景结果。';
        } else {
            $lines[] = '| 场景 | 指标 | 目标 | 实测 | 结论 |';
            $lines[] = '| --- | --- | ---: | ---: | --- |';
            foreach ($scenarios as $name => $scenario) {
                if (!is_array($scenario)) {
                    continue;
                }
                foreach (($scenario['checks'] ?? []) as $check) {
                    if (!is_array($check)) {
                        continue;
                    }
                    $lines[] = '| ' . self::escape((string) $name)
                        . ' | ' . self::escape((string) ($check['name'] ?? ''))
                        . ' | ' . self::escape((string) ($check['target'] ?? ''))
                        . ' | ' . self::escape((string) ($check['actual'] ?? ''))
                        . ' | ' . (($check['pass'] ?? false) === true ? 'PASS' : 'FAIL') . ' |';
                }
            }
            $lines[] = '';
            $lines[] = '### 场景总览';
            $lines[] = '';
            $lines[] = '| 场景 | 请求数 | QPS | P50 ms | P95 ms | P99 ms | 错误率 | 传输错误 | 5xx |';
            $lines[] = '| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |';
            foreach ($scenarios as $name => $scenario) {
                $metrics = is_array($scenario['metrics'] ?? null) ? $scenario['metrics'] : [];
                $lines[] = '| ' . self::escape((string) $name)
                    . ' | ' . (string) ($metrics['requests'] ?? 0)
                    . ' | ' . (string) ($metrics['qps'] ?? 0)
                    . ' | ' . (string) ($metrics['p50_ms'] ?? 0)
                    . ' | ' . (string) ($metrics['p95_ms'] ?? 0)
                    . ' | ' . (string) ($metrics['p99_ms'] ?? 0)
                    . ' | ' . (string) ($metrics['error_rate'] ?? 1)
                    . ' | ' . (string) ($metrics['transport_errors'] ?? 0)
                    . ' | ' . (string) ($metrics['server_errors'] ?? 0) . ' |';
            }
        }
        $memory = $scenarios['memory_resident']['metrics'] ?? null;
        if (is_array($memory)) {
            $lines[] = '';
            $lines[] = '## 常驻内存采样';
            $lines[] = '';
            $lines[] = '- RSS 斜率：' . (string) ($memory['memory_slope_kib_per_round'] ?? 0) . ' KiB/轮';
            $lines[] = '- 采样点数：' . (string) ($memory['memory_samples_count'] ?? 0);
            $lines[] = '- 首轮合计 RSS：' . (string) ($memory['first_total_rss_kib'] ?? 0) . ' KiB；末轮合计 RSS：' . (string) ($memory['last_total_rss_kib'] ?? 0) . ' KiB';
        }
        $lines[] = '';
        $lines[] = '## 故障演练';
        $lines[] = '';
        $drills = $report['chaos']['drills'] ?? [];
        if (!is_array($drills) || $drills === []) {
            $lines[] = '本轮没有故障演练结果。';
        } else {
            $lines[] = '| 演练 | 结论 | 关键证据 |';
            $lines[] = '| --- | --- | --- |';
            foreach ($drills as $name => $drill) {
                if (!is_array($drill)) {
                    continue;
                }
                $summary = is_array($drill['summary'] ?? null) ? $drill['summary'] : [];
                $evidence = [];
                foreach (['recovery_ms', 'consecutive_successes', 'killed_connections', 'new_worker_pid', 'degraded_ready_observed'] as $key) {
                    if (array_key_exists($key, $summary)) {
                        $evidence[] = $key . '=' . (is_scalar($summary[$key]) ? (string) $summary[$key] : json_encode($summary[$key], JSON_UNESCAPED_SLASHES));
                    }
                }
                $lines[] = '| ' . self::escape((string) $name) . ' | ' . (($drill['pass'] ?? false) === true ? 'PASS' : 'FAIL') . ' | ' . self::escape(implode('；', $evidence)) . ' |';
            }
        }
        if (($report['dry_run'] ?? false) === true) {
            $lines[] = '';
            $lines[] = '> 注意：这是 `--dry-run` 形状自测数据，只验证报告schema、阈值判定与文件链路，不是实测性能。';
        }

        return implode("\n", $lines) . "\n";
    }

    /** @return array<string,mixed> */
    public static function dryRunBenchmark(): array
    {
        $scenario = static fn (int $requests, float $qps, float $p99): array => [
            'requests' => $requests,
            'errors' => 0,
            'error_rate' => 0.0,
            'qps' => $qps,
            'p50_ms' => round($p99 / 3, 3),
            'p95_ms' => round($p99 * 0.8, 3),
            'p99_ms' => $p99,
            'avg_ms' => round($p99 / 2.5, 3),
            'max_ms' => $p99,
            'transport_errors' => 0,
            'server_errors' => 0,
        ];

        return [
            'kind' => 'benchmark',
            'mode' => 'dry-run',
            'generated_at' => gmdate('c'),
            'environment' => self::dryRunEnvironment(),
            'thresholds' => [],
            'expected_scenarios' => ['health_light', 'auth_login', 'auth_reads', 'smooth_reload', 'memory_resident'],
            'scenarios' => [
                'health_light' => $scenario(400, 200.0, 8.0),
                'auth_login' => $scenario(8, 4.0, 500.0),
                'auth_reads' => $scenario(300, 150.0, 20.0),
                'smooth_reload' => $scenario(300, 150.0, 20.0) + ['workers_replaced' => 1],
                'memory_resident' => $scenario(300, 150.0, 20.0) + [
                    'memory_slope_kib_per_round' => 0.0,
                    'memory_samples_count' => 4,
                    'first_total_rss_kib' => 80000,
                    'last_total_rss_kib' => 80000,
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    public static function dryRunChaos(): array
    {
        return [
            'kind' => 'chaos',
            'mode' => 'dry-run',
            'generated_at' => gmdate('c'),
            'environment' => self::dryRunEnvironment(),
            'expected_drills' => ['database_restart', 'redis_degradation', 'worker_restart'],
            'drills' => [
                'database_restart' => ['pass' => true, 'recovery_ms' => 500, 'consecutive_successes' => 3, 'killed_connections' => 2],
                'redis_degradation' => ['pass' => true, 'recovery_ms' => 600, 'degraded_ready_observed' => true],
                'worker_restart' => ['pass' => true, 'recovery_ms' => 800, 'new_worker_pid' => 12345, 'state_consistent' => true],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function dryRunEnvironment(): array
    {
        return [
            'base_url' => 'http://127.0.0.1:8791',
            'port' => 8791,
            'worker_count' => 2,
            'cpu_cores' => 2,
            'memory_mib' => 4096,
        ];
    }

    /** @param array<string,mixed> $metrics @return array<string,int|float> */
    private static function numericMetrics(array $metrics): array
    {
        $result = [];
        foreach ($metrics as $key => $value) {
            if (is_int($value) || is_float($value)) {
                $result[(string) $key] = $value;
            } elseif (is_numeric($value)) {
                $result[(string) $key] = (float) $value;
            }
        }

        return $result;
    }

    private static function escape(string $value): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', ' ', ' '], $value);
    }
}
