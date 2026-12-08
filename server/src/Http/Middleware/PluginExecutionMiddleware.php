<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Http\BizKernel;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 把契约插件 HTTP 路由包进 BizKernel 的受控插件执行上下文。
 * 路由只命中宿主契约构建出的 method+path+handler 绑定；契约外路由直接放行，
 * 同一路径处理器被换绑时明确失败，不能绕过主体绑定执行。
 */
final class PluginExecutionMiddleware implements MiddlewareInterface
{
    private readonly PluginExecutionCatalog $catalog;

    private readonly RequestContextStore $contexts;

    public function __construct(?PluginExecutionCatalog $catalog = null, ?RequestContextStore $contexts = null)
    {
        $this->catalog = $catalog ?? PluginExecutionCatalog::fromDefaultFile();
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function process(Request $request, callable $handler): Response
    {
        $route = $request->route;
        $method = strtoupper($request->method());
        $path = $route->getPath();
        if (!$this->catalog->hasHttpRoute($method, $path)) {
            return $this->response(($handler)($request));
        }
        $routeCallback = $route->getCallback();
        $handlerKey = PluginExecutionCatalog::resolveHandlerKey($routeCallback);
        if ($handlerKey === null || $this->catalog->pluginForHttp($method, $path, $handlerKey) === null) {
            throw new ConnectionAccessException('插件 HTTP 路由处理器与宿主注册绑定不一致');
        }
        $kernel = BizKernel::fromWebman();
        if (!$kernel instanceof BizKernel) {
            throw new ConnectionAccessException('插件 HTTP 路由缺少宿主业务内核，不能进入受控执行上下文');
        }
        $requestId = $this->contexts->ensure($request)->requestId;
        $response = $kernel->dispatchPluginHttpRoute(
            $method,
            $path,
            $handlerKey,
            $routeCallback,
            static fn (): mixed => ($handler)($request),
            $requestId,
        );

        return $this->response($response);
    }

    private function response(mixed $response): Response
    {
        if (!$response instanceof Response) {
            throw new \RuntimeException('插件执行中间件下游必须返回 Response');
        }

        return $response;
    }
}
