<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 宿主生成插件路由表的唯一装配点。
 * 路由表只携带 method/path/handler 登记数据；执行体解析与实例化全部留在 BizKernel 内部。
 */
final class PluginHttpEntry
{
    private function __construct()
    {
    }

    public static function callback(string $method, string $path, string $handlerKey): \Closure
    {
        return static function (Request $request) use ($method, $path, $handlerKey): Response {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                throw new ConnectionAccessException('plugin HTTP route lacks the host business kernel');
            }
            $requestId = (new RequestContextStore())->ensure($request)->requestId;

            return $kernel->dispatchPluginHttp($method, $path, $handlerKey, $request, $requestId);
        };
    }
}
