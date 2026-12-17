#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

$root = dirname(__DIR__, 2);
require $root . '/server/vendor/autoload.php';
require $root . '/tests/release-gate/SecurityChecklistTest.php';

$path = $argv[1] ?? $root . '/docs/release/security-checklist-matrix.json';
$rows = Sandadmin\Tests\ReleaseGate\SecurityChecklistTest::rows();
$active = 0;
$pending = 0;
foreach ($rows as $row) {
    if ($row['state'] === 'active') {
        $active++;
    }
    if ($row['state'] === 'pending') {
        $pending++;
    }
}
$payload = [
    'generated_at' => gmdate('c'),
    'active_count' => $active,
    'pending_count' => $pending,
    'rows' => $rows,
];
$json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false || file_put_contents($path, $json . "\n") === false) {
    fwrite(STDERR, "安全能力矩阵写入失败\n");
    exit(1);
}
echo 'active=' . $active . ' pending=' . $pending . PHP_EOL;
