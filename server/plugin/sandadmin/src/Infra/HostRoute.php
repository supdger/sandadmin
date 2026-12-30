<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use FastRoute\RouteCollector;
use Sandadmin\Bootstrap\KernelLocationGuard;
use Sandadmin\Bootstrap\PluginActivation;
use Webman\Route;

/** 宿主路由装载入口：装载期间记下每条路由由哪个插件注册，供运行期启停闸判定归属。 */
class HostRoute extends Route
{
    /** @param mixed $paths */
    #[\Override]
    public static function load($paths): void
    {
        parent::load($paths);
        $collector = self::$collector;
        PluginActivation::mountRoutes(
            KernelLocationGuard::assert(base_path()),
            $collector instanceof SourceRouteCollector ? $collector->sources() : [],
        );
    }

    #[\Override]
    public static function setCollector(RouteCollector $route): void
    {
        $roots = PluginActivation::pluginRoots(KernelLocationGuard::assert(base_path()));
        parent::setCollector(new SourceRouteCollector($route, $roots));
        // 框架把该属性标注为数组，但只做下标读写；装载开始时会先清空，因此在此时换上
        (new \ReflectionProperty(Route::class, 'fallbackRoutes'))->setValue(null, new SourceFallbackRoutes($roots));
    }
}
