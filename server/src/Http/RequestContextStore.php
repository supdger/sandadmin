<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Http\TraceContext;
use Sandadmin\Domain\Runtime\ContextStoreInterface;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Infra\Runtime\ScopedContextStore;
use Webman\Http\Request;

/**
 * RequestContext 的类型化取放口与 request_id 统一入口。
 * 实际存储走 ContextStoreInterface（请求作用域，由 webman 每请求
 * Context::reset/destroy 隔离），不再直接写 Request::$context；请求收尾由
 * RuntimeGuardMiddleware 统一清键并断言无残留。ensure() 合法透传
 * x-request-id 头、否则生成，并同步绑定 RequestScope 使本请求期间的日志
 * 自动带 request_id。
 */
final class RequestContextStore
{
    private const KEY = 'request_context';

    private readonly RequestIds $requestIds;

    private readonly RequestHeaders $headers;

    private readonly RequestScope $scope;

    public function __construct(
        private readonly ContextStoreInterface $store = new ScopedContextStore(),
        ?RequestIds $requestIds = null,
        ?RequestHeaders $headers = null,
        ?RequestScope $scope = null,
    ) {
        $this->requestIds = $requestIds ?? new RequestIds();
        $this->headers = $headers ?? new RequestHeaders();
        $this->scope = $scope ?? new RequestScope();
    }

    public function set(RequestContext $context): void
    {
        $this->store->set(self::KEY, $context);
    }

    public function get(): ?RequestContext
    {
        $value = $this->store->get(self::KEY);

        return $value instanceof RequestContext ? $value : null;
    }

    /**
     * 确保当前请求已有 RequestContext 并返回；已存在则直接复用。
     * 新建时按 x-request-id 头解析（非法值重新生成），写入匿名上下文，
     * 同时把 request_id 绑进请求作用域供日志 processor 注入。
     */
    public function ensure(Request $request): RequestContext
    {
        $existing = $this->get();
        if ($existing !== null) {
            return $existing;
        }
        $requestId = $this->requestIds->resolve($this->headers->optional($request, 'x-request-id'));
        $traceparent = $this->headers->optional($request, 'traceparent');
        $trace = is_string($traceparent)
            ? TraceContext::continueFrom($traceparent, $this->headers->optional($request, 'tracestate'), $requestId)
            : null;
        $effective = $trace instanceof TraceContext ? $trace : TraceContext::generate($requestId);
        $context = new RequestContext(null, $requestId, $effective->traceId, $effective->tracestate, $effective->traceFlags);
        $this->set($context);
        $this->scope->bind($requestId, traceId: $effective->traceId);

        return $context;
    }

    public function clear(): void
    {
        $this->store->remove(self::KEY);
        $this->scope->clear();
    }

    /** 请求收尾断言：除生命周期自有键外不允许有任何残留。 */
    public function assertResidueFree(): void
    {
        $this->store->assertEmpty();
    }
}
