<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 跨进程唯一性测试的子进程入口：纯编码器按真实毫秒试发，耗尽时等下一秒。
use Sandadmin\Infra\Id\SnowflakeGenerator;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$nodeId = (int) $argv[1];
$count = (int) $argv[2];
$generator = new SnowflakeGenerator($nodeId);
$issued = 0;
while ($issued < $count) {
    $nowMs = (int) floor(microtime(true) * 1000);
    try {
        $id = $generator->tryIssue($nowMs);
    } catch (Throwable) {
        usleep(1000);
        continue;
    }
    if ($id === null) {
        usleep(1000);
        continue;
    }
    echo $id, PHP_EOL;
    $issued++;
}
