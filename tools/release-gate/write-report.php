#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** @return array<string, mixed>|null */
function readJson(string $path): ?array
{
    $text = is_file($path) ? file_get_contents($path) : false;
    $json = is_string($text) ? json_decode($text, true) : null;

    return is_array($json) ? $json : null;
}

/** @return list<array{key:string,title:string,status:string}> */
function readSteps(string $path): array
{
    $rows = [];
    foreach (explode("\n", (string) file_get_contents($path)) as $line) {
        if (trim($line) === '') {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) < 3) {
            continue;
        }
        $rows[] = ['key' => $parts[0], 'title' => $parts[1], 'status' => $parts[2]];
    }

    return $rows;
}

/** @param list<array{key:string,title:string,status:string}> $steps */
function stepStatus(array $steps, string $key): string
{
    foreach ($steps as $step) {
        if ($step['key'] === $key) {
            return $step['status'];
        }
    }

    return 'missing';
}

function mark(string $status): string
{
    return match ($status) {
        'pass' => '通过',
        'pending' => '待激活',
        default => '未通过',
    };
}

/** @param list<string> $lines */
function writeLines(string $path, array $lines): void
{
    if (file_put_contents($path, implode("\n", $lines) . "\n") === false) {
        throw new RuntimeException('报告写入失败：' . $path);
    }
}

$root = dirname(__DIR__, 2);
$stepFile = $argv[1] ?? '';
$out = $argv[2] ?? $root . '/docs/release/latest-gate-report.md';
if ($stepFile === '' || !is_file($stepFile)) {
    fwrite(STDERR, "用法：php tools/release-gate/write-report.php STEPS.tsv [报告.md]\n");
    exit(1);
}

$steps = readSteps($stepFile);
$highJson = readJson($root . '/docs/release/high-standard-report.json');
$high = $highJson ?? [];
$matrixJson = readJson($root . '/docs/release/security-checklist-matrix.json');
$matrix = $matrixJson ?? [];
$pending = is_int($matrix['pending_count'] ?? null) ? $matrix['pending_count'] : 0;
$active = is_int($matrix['active_count'] ?? null) ? $matrix['active_count'] : 0;
$securityStep = stepStatus($steps, 'security-checklist');
$matrixStep = stepStatus($steps, 'matrix-export');
$securityGate = $securityStep !== 'pass' || $matrixStep !== 'pass' || $matrixJson === null ? 'fail' : ($pending > 0 ? 'pending' : 'pass');
$auditKeys = ['dependency-audit', 'test-integrity', 'naming-check', 'pre-merge'];
$auditGate = 'pass';
foreach ($auditKeys as $key) {
    if (stepStatus($steps, $key) !== 'pass') {
        $auditGate = 'fail';
    }
}
$perfGate = stepStatus($steps, 'perf-chaos');
if ($perfGate === 'missing') {
    $perfGate = 'pending';
}
$highStep = stepStatus($steps, 'high-standard');
$highGate = $highStep === 'pass' && $highJson !== null && ($high['overall'] ?? 'fail') === 'pass' ? 'pass' : 'fail';
$gates = [
    ['高标准成熟框架清单机器核验', $highGate, 'tools/release-gate/check-high-standard.php'],
    ['安全稳定审计项闭环', $auditGate, 'composer audit、测试完整性、命名检查、合并前快门禁'],
    ['真实双库压测与故障演练', $perfGate, $perfGate === 'pending' ? '等待 tools/perf/gate.php 随压测 PR 合入 main 后自动激活' : 'tools/perf/gate.php'],
    ['独立安全清单复查', $securityGate, 'tests/release-gate/SecurityChecklistTest.php'],
];
$releasable = true;
foreach ($gates as $gate) {
    if ($gate[1] !== 'pass') {
        $releasable = false;
    }
}

$lines = [
    '# 发版四道关最新核验报告',
    '',
    '- 生成时间：' . gmdate('c'),
    '- 总结论：' . ($releasable ? '可以进入发版' : '不能发版'),
    '- 安全能力矩阵：已落地实测 ' . $active . ' 项，待前置合入 ' . $pending . ' 项',
    '',
    '## 四道关结论',
    '',
    '| 关卡 | 当前状态 | 口径 |',
    '| --- | --- | --- |',
];
foreach ($gates as $gate) {
    $lines[] = '| ' . $gate[0] . ' | ' . mark($gate[1]) . ' | ' . str_replace('|', '\\|', $gate[2]) . ' |';
}
$lines = array_merge($lines, [
    '',
    '## 命令执行清单',
    '',
    '| 检查 | 结果 |',
    '| --- | --- |',
]);
foreach ($steps as $step) {
    $lines[] = '| ' . $step['title'] . ' | ' . mark($step['status']) . ' |';
}
$lines = array_merge($lines, [
    '',
    '## 高标准清单明细',
    '',
    '| 核验项 | 结果 | 证据 |',
    '| --- | --- | --- |',
]);
if ($highJson === null) {
    $lines[] = '| 高标准核验报告 | FAIL | 报告缺失或 JSON 非法，不能引用旧结果 |';
}
foreach (($high['checks'] ?? []) as $check) {
    if (!is_array($check)) {
        continue;
    }
    $evidence = implode('<br>', array_map(static fn (mixed $x): string => str_replace('|', '\\|', (string) $x), $check['evidence'] ?? []));
    $lines[] = '| ' . (string) ($check['title'] ?? '') . ' | ' . strtoupper((string) ($check['status'] ?? 'fail')) . ' | ' . $evidence . ' |';
}
$lines = array_merge($lines, [
    '',
    '## 独立安全清单能力矩阵',
    '',
    '| 安全项 | 状态 | 证据或缺口 | 激活条件 |',
    '| --- | --- | --- | --- |',
]);
if ($matrixJson === null) {
    $lines[] = '| 安全能力矩阵 | 未通过 | 矩阵缺失或 JSON 非法，不能引用旧结果 | 重新实跑矩阵导出 |';
}
foreach (($matrix['rows'] ?? []) as $row) {
    if (!is_array($row)) {
        continue;
    }
    $state = (string) ($row['state'] ?? 'pending');
    $label = $state === 'active' ? '已落地实测通过' : '待前置 PR 合入后自动激活';
    $lines[] = '| ' . (string) ($row['title'] ?? '') . ' | ' . $label . ' | ' . str_replace('|', '\\|', (string) ($row['evidence'] ?? '')) . ' | ' . str_replace('|', '\\|', (string) ($row['activation'] ?? '')) . ' |';
}
$lines[] = '';
$lines[] = 'pending 不代表通过；四道关任一未通过或待激活时，本门禁退出非零。';

writeLines($out, $lines);
foreach ($gates as $gate) {
    echo $gate[0] . '：' . mark($gate[1]) . PHP_EOL;
}
echo '报告：' . $out . PHP_EOL;
exit($releasable ? 0 : 2);
