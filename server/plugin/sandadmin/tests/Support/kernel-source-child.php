<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 独立进程核验 vendor 内核来源：父进程的类都来自本仓，无法在同进程内构造正式包加载现场。
// 用法：php kernel-source-child.php <宿主目录> <ClassLoader.php> <场景> <包外源码目录>

use Composer\Autoload\ClassLoader;
use Sandadmin\Infra\ComposerKernelAdapter;
use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelPathOptions;
use Sandadmin\Infra\KernelPaths;

[, $hostRoot, $classLoaderFile, $scenario, $outsideSrc] = $argv;
require $classLoaderFile;

$packageRoot = $hostRoot . '/vendor/supdger/sandadmin-kernel';
$loader = new ClassLoader($scenario === 'unregistered' ? null : $hostRoot . '/vendor');
$loader->addPsr4('Sandadmin\\', $packageRoot . '/src');
if ($scenario === 'classmap') {
    $loader->addClassMap([KernelPaths::class => $outsideSrc . '/Infra/KernelPaths.php']);
}
$loader->register();
if ($scenario === 'second-loader') {
    $second = new ClassLoader($outsideSrc);
    $second->addPsr4('Sandadmin\\', $outsideSrc);
    $second->register();
}
if ($scenario === 'preloaded') {
    require $outsideSrc . '/Infra/KernelPaths.php';
}

$reason = (new ComposerKernelAdapter())->violationReason($hostRoot, $packageRoot);
$startError = null;
try {
    KernelPaths::fromHostRoot($hostRoot, options: new KernelPathOptions(readEnvironment: false));
} catch (KernelLocationException $error) {
    $startError = $error->getMessage();
}
echo json_encode(['reason' => $reason, 'start_error' => $startError], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
