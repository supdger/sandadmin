<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use Sandadmin\Bootstrap\PluginActivation;
use Webman\Route\Route as RouteItem;

/**
 * 转发给 Webman 的收集器，同时按注册时的调用栈登记路由来自哪个插件。
 * 处理器可以是宿主类或公共类，只看处理器定义位置会漏掉这类插件路由。
 */
final class SourceRouteCollector extends RouteCollector
{
    /** @var array<string, string> 路由键 => 插件目录名 */
    private array $sources = [];

    /** @param array<string, string> $roots 目录前缀 => 插件目录名 */
    public function __construct(private readonly RouteCollector $collector, private readonly array $roots)
    {
        parent::__construct(new Std(), new GroupCountBased());
    }

    /**
     * @param string|string[] $httpMethod
     * @param string          $route
     * @param mixed           $handler
     */
    #[\Override]
    public function addRoute($httpMethod, $route, $handler): void
    {
        $this->collector->addRoute($httpMethod, $route, $handler);
        $registered = is_array($handler) ? $handler['route'] ?? null : null;
        if ($this->roots === [] || !$registered instanceof RouteItem) {
            return;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $app = PluginActivation::fileApp($frame['file'] ?? '', $this->roots);
            if ($app !== null) {
                $this->sources[PluginActivation::routeKey($registered)] = $app;

                return;
            }
        }
    }

    /** @param string $prefix */
    #[\Override]
    public function addGroup($prefix, callable $callback): void
    {
        $this->collector->addGroup($prefix, $callback);
    }

    /** @return array<string, string> */
    public function sources(): array
    {
        return $this->sources;
    }
}
