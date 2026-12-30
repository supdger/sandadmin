<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use Sandadmin\Bootstrap\KernelLocationGuard;
use Sandadmin\Bootstrap\PluginActivation;
use Webman\Route;

/**
 * 只装载装配快照登记的路由文件。
 *
 * 调用 load([]) 不向 Webman 传任何目录；框架收尾的注解扫描会遍历全部控制器，
 * 在这里换成逐个装载已登记文件，注解路由因此不生效。
 */
final class AssemblyRoute extends Route
{
    #[\Override]
    protected static function loadAnnotationRoutes(): void
    {
        $snapshot = AssemblyConfig::snapshot();
        if ($snapshot === null) {
            throw KernelLocationException::invalidAssembly('routes', '装配快照未就位，拒绝加载路由');
        }
        $paths = KernelLocationGuard::assert(base_path());
        $blocked = PluginActivation::blocked($paths);
        $loaded = [];
        foreach ($snapshot->routeFiles as $file) {
            if (!PluginActivation::skipsRouteFile($file, $blocked)) {
                $before = count(self::getRoutes());
                AssemblyConfig::readFile($file);
                $loaded += PluginActivation::collectFileRoutes($paths, $file, array_slice(self::getRoutes(), $before));
            }
        }
        PluginActivation::mountRoutes($paths, $loaded);
    }
}
