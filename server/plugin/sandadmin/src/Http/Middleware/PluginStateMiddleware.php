<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Bootstrap\PluginActivation;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 插件应用请求（默认路由、注解路由、旧式路由、静态文件）的启停闸；
 * 宿主全局中间件不作用于插件应用，故以 '@' 键单独挂载。
 */
final readonly class PluginStateMiddleware implements MiddlewareInterface
{
    /** @param string|null $app 固定归属的插件目录名；空表示按请求判定 */
    public function __construct(private ?string $app = null)
    {
    }

    public function process(Request $request, callable $handler): Response
    {
        $allowed = $this->app === null ? PluginActivation::allowsHttpRequest($request) : PluginActivation::allowsApp($this->app);
        if (!$allowed) {
            $contexts = new RequestContextStore();
            $requestId = $contexts->ensure($request)->requestId;
            $contexts->clear();

            return (new JsonErrorResponse())->fromBody(new ErrorBody(
                403,
                ErrorCodeRegistry::PLUGIN_DISABLED,
                ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DISABLED),
                [],
                $requestId,
            ));
        }
        $response = ($handler)($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException('plugin state middleware downstream must return a Response');
        }

        return $response;
    }
}
