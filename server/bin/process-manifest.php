#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

// 输出 webman 同口径启用进程清单；release-sequence 用它校验 master 进程拓扑。
chdir(dirname(__DIR__));
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    exit(\Sandadmin\Infra\Runtime\ProcessManifest::main(dirname(__DIR__)));
} catch (\Throwable $error) {
    fwrite(STDERR, 'process manifest failed: ' . $error::class . ' ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
