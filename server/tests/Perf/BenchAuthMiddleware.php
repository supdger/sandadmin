<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Domain\Tenancy\SingleOrgContextProvider;
use Sandadmin\Application\Error\ErrorResponder;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\Middleware\AuthMiddleware;
use Sandadmin\Http\Middleware\ErrorMiddleware;
use Sandadmin\Http\RequestContextStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/** 组合真实鉴权中间件与内存夹具；不改鉴权中间件语义。 */
final class BenchAuthMiddleware implements MiddlewareInterface
{
    private readonly ErrorMiddleware $errors;

    private readonly AuthMiddleware $auth;

    public function __construct()
    {
        $contexts = new RequestContextStore();
        $this->errors = new ErrorMiddleware(new ErrorResponder(new BenchErrorLogger()), new JsonErrorResponse(), $contexts);
        $this->auth = new AuthMiddleware(new BenchAuthenticator(), $contexts, orgProvider: new SingleOrgContextProvider());
    }

    public function process(Request $request, callable $handler): Response
    {
        return $this->errors->process(
            $request,
            fn (Request $inner): Response => $this->auth->process($inner, $handler),
        );
    }
}
