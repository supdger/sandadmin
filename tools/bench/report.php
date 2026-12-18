#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 从压测输出目录的 result.json/env.json 重新生成 report.md。
// 用法：php tools/bench/report.php <输出目录>
// 本脚本只复述已落盘实测值；缺字段即失败，不估算、不补数。

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$dir = $_SERVER['argv'][1] ?? null;
if (!is_string($dir) || $dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "用法：php tools/bench/report.php <输出目录>\n");
    exit(2);
}
$resultFile = rtrim($dir, '/') . '/result.json';
$envFile = rtrim($dir, '/') . '/env.json';
$result = json_decode((string) file_get_contents($resultFile), true);
$env = json_decode((string) file_get_contents($envFile), true);
if (!is_array($result) || !is_array($result['scenarios'] ?? null) || !is_array($env)) {
    fwrite(STDERR, "result.json 或 env.json 缺失/形状非法，拒绝生成报告\n");
    exit(1);
}

$lines = [
    '# SandAdmin 压测报告',
    '',
    '数字来自本目录 `result.json` 的已实跑结果；本脚本不做估算。',
    '',
    '- PHP：' . (string) ($env['php'] ?? '未知'),
    '- worker 数：' . (string) ($env['workers'] ?? '未知'),
    '- 时间（UTC）：' . (string) ($env['time_utc'] ?? '未知'),
    '- 门禁：' . (($result['gate']['pass'] ?? false) === true ? 'PASS' : 'FAIL'),
    '',
    '| 场景 | QPS 中位 | P50 μs | P99 μs | 传输错误/10万请求 | 非预期状态率 |',
    '| --- | ---: | ---: | ---: | ---: | ---: |',
];
foreach ($result['scenarios'] as $name => $row) {
    if (!is_array($row)) {
        fwrite(STDERR, "场景结果形状非法\n");
        exit(1);
    }
    foreach (['qps_median', 'p50_us_median', 'p99_us_median', 'transport_errors_per_100k', 'wrong_status_rate'] as $key) {
        if (!array_key_exists($key, $row)) {
            fwrite(STDERR, '场景 ' . $name . ' 缺字段 ' . $key . "，拒绝补数\n");
            exit(1);
        }
    }
    $lines[] = '| ' . $name . ' | ' . $row['qps_median'] . ' | ' . $row['p50_us_median'] . ' | ' . $row['p99_us_median'] . ' | ' . $row['transport_errors_per_100k'] . ' | ' . $row['wrong_status_rate'] . ' |';
}
$lines[] = '';
$lines[] = '公开 Go(Gin)/Java(Spring Boot) 对照口径见 `server/plugin/sandadmin/tests/Perf/README.md`；那些数字只作参照系，不与本轮直接等价。';
$target = rtrim($dir, '/') . '/report.md';
if (file_put_contents($target, implode("\n", $lines) . "\n") === false) {
    fwrite(STDERR, "无法写入 report.md\n");
    exit(1);
}
echo $target . "\n";
