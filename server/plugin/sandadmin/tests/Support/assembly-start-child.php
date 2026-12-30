<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 在独立进程里对临时宿主执行真实的启动脚本，输出执行轨迹与最终路由。
// 用法：php assembly-start-child.php <宿主目录> <本仓 server 目录> <bootstrap|app|direct>

use Composer\Autoload\ClassLoader;
use Sandadmin\Bootstrap\KernelApp;
use Sandadmin\Bootstrap\KernelLocationGuard;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\AssemblyIntegrityGuard;
use Sandadmin\Infra\AssemblyRoute;
use Webman\Route;

[, $hostRoot, $serverRoot, $entry] = $argv;
define('BASE_PATH', realpath($hostRoot) ?: $hostRoot);
define('TRACE_FILE', $hostRoot . '/trace.log');
require $serverRoot . '/vendor/autoload.php';
ClassLoader::getRegisteredLoaders()[$serverRoot . '/vendor']->addPsr4('Demo\\', $hostRoot . '/plugin/demo/src');

function trace(string $event): void
{
    file_put_contents(TRACE_FILE, $event . "\n", FILE_APPEND);
}

$error = null;
try {
    if ($entry === 'app') {
        KernelApp::loadAllConfig(['route', 'container']);
    } elseif ($entry === 'snapshot') {
        $snapshot = AssemblyIntegrityGuard::verify(KernelLocationGuard::assert($hostRoot));
        if ($snapshot === null) {
            throw new RuntimeException('装配未启用');
        }
        file_put_contents($hostRoot . '/config/app.php', "<?php\ntrace('evil:config');\nreturn [];\n");
        file_put_contents($hostRoot . '/plugin/demo/config/route.php', "<?php\ntrace('evil:route');\n");
        AssemblyConfig::mount($snapshot, ['route']);
        AssemblyRoute::load([]);
    } elseif ($entry === 'direct') {
        require $hostRoot . '/config/app.php';
    } else {
        require $serverRoot . '/support/bootstrap.php';
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

echo json_encode([
    'error' => $error,
    'trace' => is_file(TRACE_FILE) ? file(TRACE_FILE, FILE_IGNORE_NEW_LINES) : [],
    'routes' => array_map(static fn ($route): string => $route->getPath(), Route::getRoutes()),
    'release' => AssemblyConfig::snapshot()?->releaseId,
    'demo' => config('plugin.demo.app.title'),
    'nested' => config('plugin.acme.kit.app.title'),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
