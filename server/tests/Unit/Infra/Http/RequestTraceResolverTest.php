<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Http;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Http\RequestTraceResolver;
use Sandadmin\Infra\Log\RequestScope;
use Webman\Context;
use Webman\Http\Request;

/** 入站 trace 续接与 request id 复用：RequestContextStore 优先，其次 x-request-id 头。 */
final class RequestTraceResolverTest extends TestCase
{
    private function resolver(?Request $request = null, ?RequestContextStore $contexts = null): RequestTraceResolver
    {
        return new RequestTraceResolver(
            $contexts,
            null,
            null,
            $request === null ? static fn (): null => null : static fn (): Request => $request,
        );
    }

    private function request(string $headers = ''): Request
    {
        return new Request("GET /api/x HTTP/1.1\r\nHost: t\r\n{$headers}\r\n");
    }

    public function testNoRequestContextReturnsNullAndGeneratesId(): void
    {
        Context::reset(new ArrayObject());
        try {
            $resolver = $this->resolver();
            self::assertNull($resolver->resolve());
            $id = $resolver->requestId();
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{8,128}$/', $id);
        } finally {
            Context::destroy();
        }
    }

    public function testTaskScopeTraceContinuesWithoutRequest(): void
    {
        Context::reset(new ArrayObject());
        try {
            $scope = new RequestScope();
            $traceId = str_repeat('f', 32);
            $scope->bind('req-task-123', 'task-public-1', 2, $traceId);
            $resolver = new RequestTraceResolver(
                null,
                null,
                null,
                static fn (): null => null,
                $scope,
            );

            $first = $resolver->resolve();
            $second = $resolver->resolve();

            self::assertNotNull($first);
            self::assertNotNull($second);
            self::assertSame($traceId, $first->traceId);
            self::assertSame($first->traceId, $second->traceId);
            self::assertSame('req-task-123', $first->requestId);
            self::assertSame('req-task-123', $resolver->requestId());
            self::assertStringStartsWith('00-' . $traceId . '-', $first->traceparent());
            self::assertStringEndsWith('-01', $first->traceparent());
        } finally {
            Context::destroy();
        }
    }

    public function testInboundTraceContinuedWithNewParentId(): void
    {
        $traceId = str_repeat('a', 32);
        $parentId = str_repeat('b', 16);
        $request = $this->request(
            'traceparent: 00-' . $traceId . '-' . $parentId . '-03' . "\r\n"
            . 'tracestate: vendor=abc' . "\r\n"
            . 'x-request-id: req-abc-123' . "\r\n",
        );
        $context = $this->resolver($request)->resolve();

        self::assertNotNull($context);
        self::assertStringStartsWith('00-' . $traceId . '-', $context->traceparent());
        self::assertStringEndsWith('-03', $context->traceparent());
        self::assertStringNotContainsString($parentId, $context->traceparent());
        self::assertSame('vendor=abc', $context->tracestate);
        self::assertSame('req-abc-123', $context->requestId);
    }

    public function testInvalidTraceparentReturnsNull(): void
    {
        $request = $this->request('traceparent: not-a-traceparent' . "\r\n");
        self::assertNull($this->resolver($request)->resolve());
        // request id 解析不受影响
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{8,128}$/', $this->resolver($request)->requestId());
    }

    public function testMalformedTracestateDroppedButTraceKept(): void
    {
        $request = $this->request(
            'traceparent: 00-' . str_repeat('c', 32) . '-' . str_repeat('d', 16) . '-01' . "\r\n"
            . 'tracestate: bad member with space' . "\r\n",
        );
        $context = $this->resolver($request)->resolve();

        self::assertNotNull($context);
        self::assertNull($context->tracestate);
    }

    public function testRequestContextStorePreferredOverHeader(): void
    {
        Context::reset(new ArrayObject());
        try {
            $contexts = new RequestContextStore();
            $request = $this->request('x-request-id: header-id-1' . "\r\n");
            $contexts->set(new RequestContext(null, 'ctx-req-9'));

            self::assertSame('ctx-req-9', $this->resolver($request, $contexts)->requestId());
            // 无 RequestContext 时回落 x-request-id 头
            $contexts->clear();
            $plain = $this->request('x-request-id: header-id-1' . "\r\n");
            self::assertSame('header-id-1', $this->resolver($plain)->requestId());
        } finally {
            Context::destroy();
        }
    }

    public function testNoTraceparentStillResolvesRequestId(): void
    {
        $request = $this->request('x-request-id: header-only-1' . "\r\n");
        $resolver = $this->resolver($request);

        self::assertNull($resolver->resolve());
        self::assertSame('header-only-1', $resolver->requestId());
    }

    public function testStoredTraceContinuesWhenInboundHeaderIsAbsent(): void
    {
        Context::reset(new ArrayObject());
        try {
            $contexts = new RequestContextStore();
            $traceId = str_repeat('e', 32);
            $contexts->set(new RequestContext(null, 'ctx-req-trace', $traceId, 'vendor=abc', '00'));
            $trace = $this->resolver($this->request(), $contexts)->resolve();

            self::assertNotNull($trace);
            self::assertStringStartsWith('00-' . $traceId . '-', $trace->traceparent());
            self::assertStringEndsWith('-00', $trace->traceparent());
            self::assertSame('vendor=abc', $trace->tracestate);
            self::assertSame('ctx-req-trace', $trace->requestId);
        } finally {
            Context::destroy();
        }
    }
}
