<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 在独立进程里按正常启动脚本装载临时宿主，输出最终路由表与实际生效的契约代次。
// 用法：php package-host-child.php <临时宿主 server 目录> <本仓 server 目录>

use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Contract\HostGeneration;
use Webman\Route;

[, $hostRoot, $serverRoot] = $argv;
define('BASE_PATH', realpath($hostRoot) ?: $hostRoot);
require $serverRoot . '/vendor/autoload.php';
// 内核类改从临时宿主加载，读到的才是本次发布进去的生成物
spl_autoload_register(static function (string $class) use ($hostRoot): void {
    // 固定代次后，生成类由启动脚本登记的类表决定从哪里加载
    if (str_starts_with($class, 'Sandadmin\\Contract\\Generated\\') && HostGeneration::pinned() !== null) {
        return;
    }
    $file = $hostRoot . '/plugin/sandadmin/src/' . str_replace('\\', '/', substr($class, strlen('Sandadmin\\'))) . '.php';
    if (str_starts_with($class, 'Sandadmin\\') && is_file($file)) {
        require $file;
    }
}, true, true);
require $hostRoot . '/support/bootstrap.php';
GeneratedIntegrity::assert($hostRoot);

echo json_encode([
    'release' => HostGeneration::pinned()?->releaseId,
    'permissions_file' => (new ReflectionClass(PermissionRegistry::class))->getFileName(),
    'routes' => array_map(static fn ($route): string => $route->getPath(), Route::getRoutes()),
], JSON_THROW_ON_ERROR);
