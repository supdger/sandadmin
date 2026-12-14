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
