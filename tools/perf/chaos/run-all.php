#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 顺序执行四类故障演练；任一失败则退出非零。 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require dirname(__DIR__) . '/realdb.php';

$options = realdbOptions($argv, ['driver' => 'pgsql15', 'memory-seconds' => '300']);
$driver = (string) $options['driver'];
$memorySeconds = max(10, (int) $options['memory-seconds']);
$scripts = [
    'db-pool-backpressure.php' => ['--port=19431'],
    'redis-disconnect.php' => ['--port=19421'],
    'reload-zero-loss.php' => ['--port=19411'],
    'memory-soak.php' => ['--port=19441', '--seconds=' . $memorySeconds],
];
$failures = [];
foreach ($scripts as $script => $extra) {
    $command = ['php', __DIR__ . '/' . $script, '--driver=' . $driver];
    foreach ($extra as $arg) {
        $command[] = $arg;
    }
    echo "== chaos " . $script . " ==\n";
    $code = realdbCommand($command, realdbRoot(), ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')]);
    if ($code !== 0) {
        $failures[] = $script;
    }
}
if ($failures !== []) {
    fwrite(STDERR, 'FAIL: ' . implode(',', $failures) . "\n");
    exit(1);
}
echo "PASS\n";
