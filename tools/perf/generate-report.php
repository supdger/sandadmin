#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use SandadminPerf\PerfMath;
use SandadminPerf\ReportGenerator;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once __DIR__ . '/lib/PerfMath.php';
require_once __DIR__ . '/lib/ReportGenerator.php';

$options = getopt('', ['input::', 'output-json::', 'output-md::', 'db-type::', 'db-version::', 'dry-run', 'quick', 'self-test', 'help']);
if (isset($options['help'])) {
    echo <<<'TEXT'
用法：php tools/perf/generate-report.php [--input=目录] [--output-json=report.json] [--output-md=report.md] [--db-type=pgsql|mysql84] [--db-version=15|17|8.4] [--dry-run] [--quick]

输入目录可包含：
  benchmark-result.json  tools/perf/run-benchmark.sh 的原始结果
  chaos-result.json      tools/perf/run-chaos.sh 的原始结果

默认把 report.json/report.md 写回输入目录。--dry-run 生成明确标注的形状自测数据；
--quick 是快档语义标记，便于 CI 与本地 60 秒内完成自测。--self-test 在临时目录验证
报告 schema、阈值门禁和双格式输出后自动清理。
TEXT;
    exit(0);
}

$dbType = (string) ($options['db-type'] ?? 'pgsql');
if (!in_array($dbType, ['pgsql', 'mysql84'], true)) {
    fwrite(STDERR, "--db-type 只支持 pgsql|mysql84\n");
    exit(2);
}
$dbVersion = $options['db-version'] ?? null;
if (is_string($dbVersion) && $dbVersion !== '') {
    $validVersions = $dbType === 'pgsql' ? ['15', '17'] : ['8.4'];
    if (!in_array($dbVersion, $validVersions, true)) {
        fwrite(STDERR, $dbType === 'pgsql' ? "pgsql --db-version 只支持 15|17\n" : "mysql84 --db-version 只支持 8.4\n");
        exit(2);
    }
}
$dryRun = array_key_exists('dry-run', $options);

if (array_key_exists('self-test', $options)) {
    $temp = sys_get_temp_dir() . '/sand-perf-report-selftest-' . bin2hex(random_bytes(4));
    if (!is_dir($temp) && !mkdir($temp, 0775, true) && !is_dir($temp)) {
        fwrite(STDERR, "无法创建报告自测临时目录\n");
        exit(2);
    }
    $code = generateReport($temp, $temp . '/report.json', $temp . '/report.md', $dbType, true, true, is_string($dbVersion) ? $dbVersion : null);
    $decoded = json_decode((string) file_get_contents($temp . '/report.json'), true);
    $markdown = (string) file_get_contents($temp . '/report.md');
    $ok = $code === 0
        && is_array($decoded)
        && ($decoded['schema_version'] ?? null) === 1
        && ($decoded['gate']['pass'] ?? false) === true
        && is_array($decoded['benchmark']['scenarios'] ?? null)
        && is_array($decoded['chaos']['drills'] ?? null)
        && str_contains($markdown, '目标 vs 实测')
        && str_contains($markdown, 'dry-run');
    foreach (glob($temp . '/*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($temp);
    echo $ok ? "报告生成器自测 PASS\n" : "报告生成器自测 FAIL\n";
    exit($ok ? 0 : 1);
}

$input = (string) ($options['input'] ?? '.');
if (!is_dir($input)) {
    fwrite(STDERR, "输入目录不存在：{$input}\n");
    exit(2);
}
$outputJson = (string) ($options['output-json'] ?? rtrim($input, '/') . '/report.json');
$outputMd = (string) ($options['output-md'] ?? rtrim($input, '/') . '/report.md');
exit(generateReport($input, $outputJson, $outputMd, $dbType, $dryRun, false, is_string($dbVersion) ? $dbVersion : null));

function generateReport(string $input, string $outputJson, string $outputMd, string $dbType, bool $dryRun, bool $quiet = false, ?string $dbVersion = null): int
{
    $benchmark = null;
    $chaos = null;
    if ($dryRun) {
        $benchmark = ReportGenerator::dryRunBenchmark();
        $chaos = ReportGenerator::dryRunChaos();
    } else {
        $benchmarkFile = rtrim($input, '/') . '/benchmark-result.json';
        $chaosFile = rtrim($input, '/') . '/chaos-result.json';
        if (is_file($benchmarkFile)) {
            $benchmark = json_decode((string) file_get_contents($benchmarkFile), true);
            if (!is_array($benchmark)) {
                fwrite(STDERR, "benchmark-result.json 不是合法 JSON 对象\n");
                return 2;
            }
        }
        if (is_file($chaosFile)) {
            $chaos = json_decode((string) file_get_contents($chaosFile), true);
            if (!is_array($chaos)) {
                fwrite(STDERR, "chaos-result.json 不是合法 JSON 对象\n");
                return 2;
            }
        }
        if ($benchmark === null && $chaos === null) {
            fwrite(STDERR, "输入目录没有 benchmark-result.json 或 chaos-result.json；形状自测请加 --dry-run\n");
            return 2;
        }
    }

    $report = ReportGenerator::build($benchmark, $chaos, $dbType, $dryRun);
    if ($dbVersion !== null) {
        $report['environment']['db_version'] = $dbVersion;
    }
    foreach ([dirname($outputJson), dirname($outputMd)] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            fwrite(STDERR, "无法创建输出目录：{$dir}\n");
            return 2;
        }
    }
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (file_put_contents($outputJson, $json) === false || file_put_contents($outputMd, ReportGenerator::renderMarkdown($report)) === false) {
        fwrite(STDERR, "报告写入失败\n");
        return 2;
    }
    if (!$quiet) {
        echo json_encode([
            'json' => $outputJson,
            'markdown' => $outputMd,
            'pass' => $report['gate']['pass'],
        ], JSON_UNESCAPED_SLASHES) . "\n";
    }

    return ($report['gate']['pass'] ?? false) === true ? 0 : 1;
}
