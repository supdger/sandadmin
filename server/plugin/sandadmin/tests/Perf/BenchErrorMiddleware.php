<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Application\Error\ErrorResponder;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\Middleware\ErrorMiddleware;
use Sandadmin\Http\RequestContextStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/** 路由级错误壳：让负例压测仍走契约错误响应。 */
final class BenchErrorMiddleware implements MiddlewareInterface
{
    private readonly ErrorMiddleware $errors;

    public function __construct()
    {
        $contexts = new RequestContextStore();
        $this->errors = new ErrorMiddleware(new ErrorResponder(new BenchErrorLogger()), new JsonErrorResponse(), $contexts);
    }

    public function process(Request $request, callable $handler): Response
    {
        return $this->errors->process($request, $handler);
    }
}
