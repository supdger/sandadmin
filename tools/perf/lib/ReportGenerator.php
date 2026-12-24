<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

require_once __DIR__ . '/Redactor.php';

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
        if ($benchmark === null && $chaos === null) {
            $failures[] = 'report: 没有 benchmark/chaos 输入记录';
        }
        foreach (self::rawRecordFailures($benchmark, 'benchmark') as $failure) {
            $failures[] = $failure;
        }
        foreach (self::rawRecordFailures($chaos, 'chaos') as $failure) {
            $failures[] = $failure;
        }
        foreach (self::environmentConsistencyFailures($benchmark, $chaos, $dbType) as $failure) {
            $failures[] = $failure;
        }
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
            $chaosEnvironment = is_array($chaos['environment'] ?? null) ? $chaos['environment'] : [];
            $environmentInstance = is_string($chaosEnvironment['isolation_instance'] ?? null) && trim((string) $chaosEnvironment['isolation_instance']) !== ''
                ? trim((string) $chaosEnvironment['isolation_instance'])
                : null;
            foreach ($rawDrills as $name => $drill) {
                if (!is_array($drill)) {
                    continue;
                }
                $evidenceFailures = self::chaosDrillEvidenceFailures((string) $name, $drill, $environmentInstance);
                $pass = ($drill['pass'] ?? false) === true && $evidenceFailures === [];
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

        return Redactor::data([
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
        ]);
    }

    /** @param array<string,mixed> $report */
    public static function renderMarkdown(array $report): string
    {
        $report = Redactor::data($report);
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
        foreach (['db_type' => '数据库', 'db_version' => '数据库版本', 'base_url' => '服务地址', 'port' => '端口', 'isolation_instance' => '隔离实例', 'php_cli' => 'PHP CLI', 'os' => '操作系统', 'machine' => '机器架构', 'cpu_cores' => 'CPU 核数', 'memory_mib' => '内存 MiB', 'worker_count' => 'Worker 数'] as $key => $label) {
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
                foreach (['recovery_ms', 'consecutive_successes', 'killed_connections', 'new_worker_pid', 'degraded_ready_observed', 'isolation_instance'] as $key) {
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
                'database_restart' => self::dryRunDrill(['recovery_ms' => 500, 'consecutive_successes' => 3, 'server_errors' => 0, 'action' => 'terminate_client_connections', 'action_exit_code' => 0, 'killed_connections' => 2]),
                'redis_degradation' => self::dryRunDrill(['recovery_ms' => 600, 'degraded_ready_observed' => true, 'live_during_fault' => true, 'controlled_5xx_only' => true, 'down_exit_code' => 0, 'up_exit_code' => 0, 'degraded_samples' => [['live_status' => 200, 'live_error' => '', 'live_body_status' => 'ok', 'ready_status' => 503, 'ready_error' => '', 'ready_body_status' => 'not_ready']]]),
                'worker_restart' => self::dryRunDrill(['recovery_ms' => 800, 'consecutive_successes' => 3, 'killed_worker_pid' => 12344, 'new_worker_pid' => 12345, 'state_consistent' => true]),
            ],
        ];
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private static function dryRunDrill(array $extra): array
    {
        $probe = static fn (string $operation): array => [
            'operation' => $operation,
            'ok' => true,
            'status' => 200,
            'latency_ms' => 1.0,
            'error' => '',
        ];

        return array_merge(['pass' => true, 'isolation_instance' => 'dry-run', 'before' => $probe('before_probe'), 'after' => [$probe('after_probe_1'), $probe('after_probe_2'), $probe('after_probe_3')], 'recovery_marker_retained' => false], $extra);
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
            'isolation_instance' => 'dry-run',
        ];
    }

    /** @param array<string,mixed>|null $raw @return list<string> */
    private static function rawRecordFailures(?array $raw, string $label): array
    {
        if ($raw === null) {
            return [];
        }
        $failures = [];
        $expectedKind = $label;
        if (($raw['kind'] ?? null) !== $expectedKind) {
            $failures[] = $label . ': kind 缺失或不是 ' . $expectedKind;
        }
        foreach (['mode', 'generated_at'] as $key) {
            if (!is_string($raw[$key] ?? null) || $raw[$key] === '') {
                $failures[] = $label . '.' . $key . ': 缺失或类型错误';
            }
        }
        $environment = $raw['environment'] ?? null;
        if (!is_array($environment)) {
            $failures[] = $label . '.environment: 缺失或类型错误';
        } else {
            foreach (self::environmentShapeFailures($environment, $label, ($raw['mode'] ?? null) === 'dry-run') as $failure) {
                $failures[] = $failure;
            }
        }

        if ($label === 'benchmark') {
            $expected = $raw['expected_scenarios'] ?? null;
            if (!is_array($expected) || $expected === [] || array_filter($expected, 'is_string') !== $expected) {
                $failures[] = 'benchmark.expected_scenarios: 缺失、损坏或类型错误';
            }
            $scenarios = $raw['scenarios'] ?? null;
            if (!is_array($scenarios)) {
                $failures[] = 'benchmark.scenarios: 缺失、损坏或类型错误';
                return $failures;
            }
            $requiredMetrics = ['requests', 'errors', 'error_rate', 'qps', 'p50_ms', 'p95_ms', 'p99_ms', 'transport_errors', 'server_errors'];
            foreach ($scenarios as $name => $metrics) {
                if (!is_array($metrics)) {
                    $failures[] = 'benchmark.' . $name . ': 记录类型错误';
                    continue;
                }
                foreach ($requiredMetrics as $metric) {
                    if (!array_key_exists($metric, $metrics)) {
                        $failures[] = 'benchmark.' . $name . '.' . $metric . ': 必需记录缺失';
                    } elseif (!is_int($metrics[$metric]) && !is_float($metrics[$metric])) {
                        $failures[] = 'benchmark.' . $name . '.' . $metric . ': 类型错误';
                    }
                }
                foreach ((self::DEFAULT_TARGETS[(string) $name] ?? []) as $targetKey => $_target) {
                    $metricKey = preg_replace('/\A(?:min|max|equals)_/', '', (string) $targetKey) ?? (string) $targetKey;
                    if (!array_key_exists($metricKey, $metrics)) {
                        $failures[] = 'benchmark.' . $name . '.' . $metricKey . ': 阈值必需记录缺失';
                    } elseif (!is_int($metrics[$metricKey]) && !is_float($metrics[$metricKey])) {
                        $failures[] = 'benchmark.' . $name . '.' . $metricKey . ': 阈值记录类型错误';
                    }
                }
                $workerErrors = $metrics['worker_errors'] ?? [];
                if (!is_array($workerErrors) || $workerErrors !== []) {
                    $failures[] = 'benchmark.' . $name . '.worker_errors: 压测子进程记录不完整';
                }
            }

            return $failures;
        }

        $expected = $raw['expected_drills'] ?? null;
        if (!is_array($expected) || $expected === [] || array_filter($expected, 'is_string') !== $expected) {
            $failures[] = 'chaos.expected_drills: 缺失、损坏或类型错误';
        }
        $drills = $raw['drills'] ?? null;
        if (!is_array($drills)) {
            $failures[] = 'chaos.drills: 缺失、损坏或类型错误';
            return $failures;
        }
        $environmentInstance = is_array($environment) && is_string($environment['isolation_instance'] ?? null) && trim((string) $environment['isolation_instance']) !== ''
            ? trim((string) $environment['isolation_instance'])
            : null;
        foreach ($drills as $name => $drill) {
            if (!is_array($drill)) {
                $failures[] = 'chaos.' . $name . ': 记录类型错误';
                continue;
            }
            if (!array_key_exists('pass', $drill) || !is_bool($drill['pass'])) {
                $failures[] = 'chaos.' . $name . '.pass: 必需记录缺失或类型错误';
            }
            foreach (self::chaosDrillEvidenceFailures((string) $name, $drill, $environmentInstance) as $failure) {
                $failures[] = $failure;
            }
            if (array_key_exists('errors', $drill) && (!is_array($drill['errors']) || array_filter($drill['errors'], 'is_string') !== $drill['errors'])) {
                $failures[] = 'chaos.' . $name . '.errors: 类型错误';
            }
        }

        return $failures;
    }

    /** @param array<string,mixed> $drill @return list<string> */
    private static function chaosDrillEvidenceFailures(string $name, array $drill, ?string $environmentInstance): array
    {
        $failures = [];
        $label = 'chaos.' . $name;
        $recoveryMs = $drill['recovery_ms'] ?? null;
        if ((!is_int($recoveryMs) && !is_float($recoveryMs)) || $recoveryMs < 0) {
            $failures[] = $label . '.recovery_ms: 恢复耗时证据缺失或类型错误';
        }
        $before = $drill['before'] ?? null;
        if (!is_array($before) || !is_bool($before['ok'] ?? null) || !is_int($before['status'] ?? null)) {
            $failures[] = $label . '.before: 故障前探测证据缺失或类型错误';
        } elseif ($before['ok'] !== true || $before['status'] < 200 || $before['status'] >= 300) {
            $failures[] = $label . '.before: 故障前探测未证明实例初始健康';
        }
        $after = $drill['after'] ?? null;
        if (!is_array($after) || $after === []) {
            $failures[] = $label . '.after: 恢复后探测证据缺失';
        } else {
            $lastProbe = null;
            foreach ($after as $index => $probe) {
                if (!is_array($probe) || !is_bool($probe['ok'] ?? null) || !is_int($probe['status'] ?? null)) {
                    $failures[] = $label . '.after.' . $index . ': 恢复后探测证据类型错误';
                    $lastProbe = null;
                    break;
                }
                $lastProbe = $probe;
            }
            if (is_array($lastProbe) && ($lastProbe['ok'] !== true || $lastProbe['status'] < 200 || $lastProbe['status'] >= 300)) {
                $failures[] = $label . '.after: 恢复后最后一次探测未证明恢复成功';
            }
        }
        $instance = $drill['isolation_instance'] ?? null;
        if (!is_string($instance) || trim($instance) === '') {
            $failures[] = $label . '.isolation_instance: 隔离实例身份标记缺失';
        } elseif ($environmentInstance !== null && trim($instance) !== $environmentInstance) {
            $failures[] = $label . '.isolation_instance: 与汇总环境隔离实例身份不一致';
        }
        foreach (self::chaosScenarioFailures($name, $drill) as $failure) {
            $failures[] = $label . '.' . $failure;
        }

        return $failures;
    }

    /** 不信任 pass 标记：按演练类型逐项复算通过条件。 @param array<string,mixed> $drill @return list<string> */
    private static function chaosScenarioFailures(string $name, array $drill): array
    {
        $failures = [];
        if (array_key_exists('errors', $drill) && $drill['errors'] !== []) {
            $failures[] = 'errors: 演练记录了错误';
        }
        if (!array_key_exists('recovery_marker_retained', $drill) || !is_bool($drill['recovery_marker_retained'])) {
            $failures[] = 'recovery_marker_retained: 恢复标记证据缺失或类型错误';
        } elseif ($drill['recovery_marker_retained'] !== false) {
            $failures[] = 'recovery_marker_retained: 恢复标记未清除';
        }
        $expected = match ($name) {
            'database_restart' => ['server_errors' => 0, 'action_exit_code' => 0],
            'redis_degradation' => ['down_exit_code' => 0, 'up_exit_code' => 0],
            'worker_restart' => ['state_consistent' => true],
            default => [],
        };
        foreach ($expected as $key => $value) {
            if (($drill[$key] ?? null) !== $value) {
                $failures[] = $key . ': 证据缺失或不满足通过条件';
            }
        }
        if ($name === 'redis_degradation') {
            foreach (self::redisFaultSampleFailures($drill) as $failure) {
                $failures[] = $failure;
            }
        }
        if ($name === 'database_restart') {
            $killed = $drill['killed_connections'] ?? null;
            $injected = match ($drill['action'] ?? null) {
                'docker_restart' => true,
                'terminate_client_connections' => is_int($killed) && $killed > 0,
                default => false,
            };
            if (!$injected) {
                $failures[] = 'action: 没有真实注入数据库故障的证据';
            }
        }
        if ($name === 'worker_restart') {
            $killedPid = $drill['killed_worker_pid'] ?? null;
            $newPid = $drill['new_worker_pid'] ?? null;
            if (!is_int($killedPid) || $killedPid < 1 || !is_int($newPid) || $newPid < 1 || $newPid === $killedPid) {
                $failures[] = 'new_worker_pid: 没有新 worker 替换被杀进程的证据';
            }
        }
        if ($name === 'database_restart' || $name === 'worker_restart') {
            $successes = $drill['consecutive_successes'] ?? null;
            $tail = is_array($drill['after'] ?? null) ? array_slice($drill['after'], -3) : [];
            $healthy = array_filter($tail, static fn (mixed $probe): bool => is_array($probe) && ($probe['ok'] ?? null) === true
                && is_int($probe['status'] ?? null) && $probe['status'] >= 200 && $probe['status'] < 300);
            if (!is_int($successes) || $successes < 3 || count($healthy) < 3) {
                $failures[] = 'consecutive_successes: 连续恢复成功不足 3 次';
            }
        }

        return $failures;
    }

    /** Redis 故障期布尔结论一律由逐次原始样本复算；汇总缺失、类型错误或冲突都失败。 @param array<string,mixed> $drill @return list<string> */
    private static function redisFaultSampleFailures(array $drill): array
    {
        $failures = [];
        $samples = $drill['degraded_samples'] ?? null;
        if (!is_array($samples) || $samples === []) {
            return ['degraded_samples: 故障期原始样本缺失'];
        }
        $degraded = false;
        $live = true;
        $controlled = true;
        $shapeValid = true;
        foreach ($samples as $index => $sample) {
            if (!is_array($sample)
                || !is_int($sample['live_status'] ?? null)
                || !is_string($sample['live_error'] ?? null)
                || !array_key_exists('live_body_status', $sample)
                || !(is_string($sample['live_body_status']) || $sample['live_body_status'] === null)
                || !is_int($sample['ready_status'] ?? null)
                || !is_string($sample['ready_error'] ?? null)
                || !array_key_exists('ready_body_status', $sample)
                || !(is_string($sample['ready_body_status']) || $sample['ready_body_status'] === null)) {
                $failures[] = 'degraded_samples.' . $index . ': 故障期原始样本缺失或类型错误';
                $shapeValid = false;
                continue;
            }
            $liveOk = $sample['live_status'] === 200 && $sample['live_error'] === ''
                && in_array($sample['live_body_status'], ['ok', 'ready'], true);
            $readyDegraded = $sample['ready_status'] === 503 && $sample['ready_error'] === ''
                && $sample['ready_body_status'] === 'not_ready';
            $uncontrolledServerError = ($sample['ready_status'] >= 500 && $sample['ready_status'] !== 503) || $sample['live_status'] >= 500;
            $degraded = $degraded || $readyDegraded;
            $live = $live && $liveOk;
            $controlled = $controlled && !$uncontrolledServerError;
        }
        if (!$shapeValid) {
            return $failures;
        }
        foreach ([
            'degraded_ready_observed' => $degraded,
            'live_during_fault' => $live,
            'controlled_5xx_only' => $controlled,
        ] as $key => $recomputed) {
            $summary = $drill[$key] ?? null;
            if (!is_bool($summary)) {
                $failures[] = $key . ': 汇总证据缺失或类型错误';
            } elseif ($summary !== $recomputed) {
                $failures[] = $key . ': 汇总值与故障期原始样本复算冲突';
            }
        }
        if (!$degraded) {
            $failures[] = 'degraded_samples: 原始样本未证明受控降级';
        }
        if (!$live) {
            $failures[] = 'degraded_samples: 原始样本未证明故障期间持续存活';
        }
        if (!$controlled) {
            $failures[] = 'degraded_samples: 原始样本出现非受控 5xx';
        }

        return $failures;
    }

    /** @param array<string,mixed> $environment @return list<string> */
    private static function environmentShapeFailures(array $environment, string $label, bool $dryRun): array
    {
        $failures = [];
        if (!array_key_exists('port', $environment) || $environment['port'] !== 8791) {
            $failures[] = $label . '.environment.port: 缺失或不是隔离端口 8791';
        }
        $baseUrl = $environment['base_url'] ?? null;
        if (!is_string($baseUrl) || !self::isLoopback8791Url($baseUrl)) {
            $failures[] = $label . '.environment.base_url: 缺失、损坏或不是 loopback:8791';
        }
        if (!is_string($environment['isolation_instance'] ?? null) || trim((string) $environment['isolation_instance']) === '') {
            $failures[] = $label . '.environment.isolation_instance: 隔离实例身份标记缺失';
        }
        if (!$dryRun) {
            if (!array_key_exists('time_utc', $environment) || !is_string($environment['time_utc'])) {
                $failures[] = $label . '.environment.time_utc: 实测环境记录缺失';
            }
            if (!is_string($environment['db_type'] ?? null) || !in_array($environment['db_type'], ['pgsql', 'mysql84'], true)) {
                $failures[] = $label . '.environment.db_type: 实测环境记录缺失或非法';
            }
            if (!is_string($environment['db_version'] ?? null) || $environment['db_version'] === '') {
                $failures[] = $label . '.environment.db_version: 实测环境记录缺失';
            }
            if (!is_int($environment['worker_count'] ?? null) || $environment['worker_count'] < 1) {
                $failures[] = $label . '.environment.worker_count: 实测环境记录缺失或非法';
            }
        }

        return $failures;
    }

    /** @param array<string,mixed>|null $benchmark @param array<string,mixed>|null $chaos @return list<string> */
    private static function environmentConsistencyFailures(?array $benchmark, ?array $chaos, string $dbType): array
    {
        $failures = [];
        $environments = [];
        foreach (['benchmark' => $benchmark, 'chaos' => $chaos] as $label => $raw) {
            if (is_array($raw) && is_array($raw['environment'] ?? null)) {
                $environments[$label] = $raw['environment'];
                if (array_key_exists('db_type', $raw['environment']) && $raw['environment']['db_type'] !== $dbType) {
                    $failures[] = $label . '.environment.db_type 与报告参数不一致';
                }
            }
        }
        if (isset($environments['benchmark'], $environments['chaos'])) {
            foreach (['base_url', 'port', 'db_version', 'worker_count', 'isolation_instance'] as $key) {
                $leftExists = array_key_exists($key, $environments['benchmark']);
                $rightExists = array_key_exists($key, $environments['chaos']);
                if ($leftExists && $rightExists && $environments['benchmark'][$key] !== $environments['chaos'][$key]) {
                    $failures[] = 'environment.' . $key . ': benchmark 与 chaos 不一致';
                }
            }
        }

        return $failures;
    }

    private static function isLoopback8791Url(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !is_string($parts['host'] ?? null) || (int) ($parts['port'] ?? 0) !== 8791) {
            return false;
        }
        $host = strtolower(trim((string) $parts['host'], "[] \t\n\r\0\x0B"));
        if (in_array($host, ['localhost', 'localhost.localdomain', '::1'], true)) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.');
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
