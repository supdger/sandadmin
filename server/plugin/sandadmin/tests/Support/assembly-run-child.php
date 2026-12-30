<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 在独立进程里经仓库真实 start.php 启动临时宿主。
// 用法：php assembly-run-child.php <宿主目录> <本仓 server 目录> start

use Composer\Autoload\ClassLoader;

[, $hostRoot, $serverRoot] = $argv;
define('BASE_PATH', realpath($hostRoot) ?: $hostRoot);
define('TRACE_FILE', $hostRoot . '/trace.log');
require $serverRoot . '/vendor/autoload.php';
ClassLoader::getRegisteredLoaders()[$serverRoot . '/vendor']->addPsr4('Demo\\', $hostRoot . '/plugin/demo/src');
function trace(string $event): void
{
    file_put_contents(TRACE_FILE, $event . "\n", FILE_APPEND);
}
require $serverRoot . '/start.php';
