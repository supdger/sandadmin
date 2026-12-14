#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 压测与故障演练准出门禁：读取 result.json，不达标退出 1。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/realdb.php';

/** @param array<string, mixed> $result @return list<string> */
function gateChaosFailures(array $result): array
{
    $failures = [];
    $suite = (string) ($result['suite'] ?? '');
    $positiveRequests = static function (array $row): bool {
        return (int) ($row['requests'] ?? 0) > 0;
    };
    $hasLostCount = static function (array $row): bool {
        return is_numeric($row['lost_requests'] ?? null);
    };

    if ($suite === 'db-pool-backpressure') {
        $recovery = is_array($result['recovery'] ?? null) ? $result['recovery'] : [];
        if (($result['backpressure_observed'] ?? false) !== true) {
            $failures[] = '缺少连接池背压证据';
        }
        if (!$positiveRequests($recovery) || !$hasLostCount($recovery)) {
            $failures[] = '缺少恢复阶段请求证据';
        }
        $recoveryErrors = is_array($recovery['errors'] ?? null) ? $recovery['errors'] : [];
        if ((int) ($recovery['lost_requests'] ?? 1) !== 0 || (int) ($recoveryErrors['status'] ?? 1) !== 0) {
            $failures[] = '恢复阶段存在丢请求或 5xx';
        }
        return $failures;
    }
    if ($suite === 'redis-disconnect') {
        if (($result['fallback_observed'] ?? false) !== true || ($result['reconnected'] ?? false) !== true) {
            $failures[] = '缺少 Redis 降级或重连证据';
        }
        if (!$positiveRequests($result) || !$hasLostCount($result)) {
            $failures[] = '缺少 Redis 演练请求证据';
        }
        $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
        if ((int) ($result['lost_requests'] ?? 1) !== 0 || (int) ($errors['status'] ?? 1) !== 0) {
            $failures[] = 'Redis 演练存在丢请求或 5xx';
        }
        return $failures;
    }
    if ($suite === 'reload-zero-loss') {
        foreach (['reload_exit_code', 'requests', 'status_5xx', 'client_errors', 'lost_requests'] as $key) {
            if (!is_numeric($result[$key] ?? null)) {
                $failures[] = '缺少 reload 证据 ' . $key;
            }
        }
        if (!$positiveRequests($result)) {
            $failures[] = 'reload 请求数为空';
        }
        if ((int) ($result['reload_exit_code'] ?? 1) !== 0 || (int) ($result['status_5xx'] ?? 1) !== 0
            || (int) ($result['client_errors'] ?? 1) !== 0 || (int) ($result['lost_requests'] ?? 1) !== 0) {
            $failures[] = 'reload 不满足零 5xx 零丢请求';
        }
        return $failures;
    }
    if ($suite === 'memory-soak') {
        $memory = is_array($result['memory'] ?? null) ? $result['memory'] : [];
        foreach (['samples', 'first_total_rss_mb', 'last_total_rss_mb', 'growth_percent'] as $key) {
            if (!is_numeric($memory[$key] ?? null)) {
                $failures[] = '缺少内存证据 ' . $key;
            }
        }
        $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
        if (!$positiveRequests($result) || !is_numeric($errors['status'] ?? null)) {
            $failures[] = '缺少内存演练请求证据';
        }
        $seconds = max(1, (int) ($result['seconds'] ?? 300));
        if ((int) ($errors['status'] ?? 1) !== 0) {
            $failures[] = '内存长跑存在 5xx';
        }
        if ((float) ($memory['growth_percent'] ?? 999) > 10.0 || (int) ($memory['samples'] ?? 0) < max(2, intdiv($seconds, 2))) {
            $failures[] = '内存增长或样本数不满足红线';
        }
        return $failures;
    }

    return ['未知演练套件或缺少 suite'];
}

$paths = array_slice($argv, 1);
if ($paths === []) {
    fwrite(STDERR, "用法：php tools/perf/gate.php <result.json或目录> [...]\n");
    exit(2);
}
$failures = [];
foreach ($paths as $path) {
    $file = is_dir($path) ? rtrim($path, '/') . '/result.json' : $path;
    if (!is_file($file)) {
        $failures[] = $path . ' 缺少 result.json';
        continue;
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)) {
        $failures[] = $file . ' JSON 非法';
        continue;
    }
    if (isset($decoded['scenarios']) && is_array($decoded['scenarios'])) {
        $gate = realdbEvaluate($decoded['scenarios']);
        foreach ((array) $gate['failures'] as $failure) {
            $failures[] = $file . ': ' . $failure;
        }
        continue;
    }
    if (array_key_exists('pass', $decoded)) {
        if ($decoded['pass'] !== true) {
            $failures[] = $file . ': 演练 pass=false';
        }
        foreach (gateChaosFailures($decoded) as $failure) {
            $failures[] = $file . ': ' . $failure;
        }
        continue;
    }
    $failures[] = $file . ' 缺少 scenarios/pass';
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL " . $failure . "\n");
    }
    exit(1);
}
echo "PASS\n";
