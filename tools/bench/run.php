#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 一键压测入口：参数原样转交 tests/perf/perf-baseline.php。
// 示例：php tools/bench/run.php --quick

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__, 2);
$script = $root . '/tests/perf/perf-baseline.php';
if (!is_file($script)) {
    fwrite(STDERR, "缺少压测编排脚本\n");
    exit(2);
}
$args = array_slice($_SERVER['argv'], 1);
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
foreach ($args as $arg) {
    $command .= ' ' . escapeshellarg((string) $arg);
}
passthru($command, $exitCode);
exit((int) $exitCode);
