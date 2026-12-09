<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Contract\Generated\RouteMetadataRegistry;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Tenancy\DefaultShardResolver;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\OrgKeyGuard;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Tenancy\SingleOrgContextProvider;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;
use Sandadmin\Http\AuthPublicRoutes;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\RequestHeaders;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 组织上下文护栏：只认 TenantContextProviderInterface 的可信解析结果，
 * 缺失、非法、停用、越权、未知分片或键前缀畸形一律拒放，绝不回落默认组织。
 * 绑定只在请求作用域存活；无论下游成功、失败还是抛异常，finally 都先让
 * 上下文对象失效再删键，避免 Workerman 常驻进程跨请求串号。
 */
final class OrgContextMiddleware implements MiddlewareInterface
{
    private const V1_ROOT = '/api/admin/v1';

    private const V1_PREFIX = '/api/admin/v1/';

    private const ORG_HEADER = 'x-org-id';

    private readonly TenantContextProviderInterface $provider;

    private readonly ShardResolverInterface $shards;

    private readonly OrgContextStore $orgContexts;

    private readonly RequestContextStore $requestContexts;

    private readonly RequestHeaders $headers;

    private readonly JsonErrorResponse $json;

    private readonly AuthPublicRoutes $publicRoutes;

    public function __construct(
        ?TenantContextProviderInterface $provider = null,
        ?ShardResolverInterface $shards = null,
        ?OrgContextStore $orgContexts = null,
        ?RequestContextStore $requestContexts = null,
        ?AuthPublicRoutes $publicRoutes = null,
    ) {
        $this->provider = $provider ?? new SingleOrgContextProvider();
        $this->shards = $shards ?? new DefaultShardResolver();
        $this->orgContexts = $orgContexts ?? new OrgContextStore();
        $this->requestContexts = $requestContexts ?? new RequestContextStore();
        $this->headers = new RequestHeaders();
        $this->json = new JsonErrorResponse();
        $this->publicRoutes = $publicRoutes ?? new AuthPublicRoutes();
    }

    public function process(Request $request, callable $handler): Response
    {
        if (!$this->appliesTo($request)) {
            return $this->downstream($request, $handler);
        }
        $requestId = $this->requestContexts->ensure($request)->requestId;
        try {
            $requestedOrgId = $this->requestedOrgId($request);
        } catch (OrgContextException $error) {
            return $this->reject($request, $error);
        }

        $userId = $this->requestContexts->get()?->user?->id;
        if ($userId === null) {
            throw new UnauthenticatedException();
        }
        try {
            $org = $this->provider->resolveOrg(new OrgResolutionInput($requestedOrgId, $userId, $requestId));
            $this->assertTrustworthy($org);
        } catch (OrgContextException $error) {
            return $this->reject($request, $error);
        } catch (\Throwable $error) {
            return $this->reject($request, OrgContextException::unavailable($error));
        }
        if ($this->orgContexts->has()) {
            throw new \RuntimeException('organization context is already bound');
        }

        $context = new SingleRequestContext($org, $requestId);
        try {
            if ($this->shards->shardKeyOf($context) !== $org->shardKey()) {
                throw OrgContextException::invalid();
            }
        } catch (OrgContextException $error) {
            return $this->reject($request, $error);
        } catch (\Throwable $error) {
            return $this->reject($request, OrgContextException::unavailable($error));
        }

        $this->orgContexts->set($context);
        try {
            $response = ($handler)($request);
        } finally {
            $context->clear();
            $this->orgContexts->clear();
        }
        if (!$response instanceof Response) {
            throw new \RuntimeException('organization context middleware downstream must return a Response');
        }

        return $response;
    }

    private function downstream(Request $request, callable $handler): Response
    {
        $response = ($handler)($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException('organization context middleware downstream must return a Response');
        }

        return $response;
    }

    private function assertTrustworthy(OrgContextInterface $org): void
    {
        if ($org->orgId() === null) {
            throw OrgContextException::required();
        }
        try {
            if ($this->shards->connectionNameOf($org->shardKey()) === '') {
                throw new \InvalidArgumentException('connection name must not be empty');
            }
            OrgKeyGuard::assertCachePrefix($org->cachePrefix());
            OrgKeyGuard::assertStoragePrefix($org->storagePrefix());
        } catch (OrgKeyException|\InvalidArgumentException $error) {
            throw OrgContextException::invalid($error);
        }
        $this->assertPrefixMatchesOrg($org);
    }

    /** 前缀必须绑定声明的组织号；只校验格式会放过 org=7 却写 org:8 的错配实现。 */
    private function assertPrefixMatchesOrg(OrgContextInterface $org): void
    {
        $orgId = $org->orgId();
        if ($orgId === null) {
            throw OrgContextException::required();
        }
        $isSingleDefault = $orgId === SingleOrgContext::DEFAULT_ORG_ID
            && $org->shardKey() === ShardResolverInterface::DEFAULT_SHARD_KEY
            && $org->cachePrefix() === 'default:'
            && $org->storagePrefix() === 'default/';
        if ($isSingleDefault) {
            return;
        }
        if ($org->cachePrefix() !== 'org:' . $orgId . ':' || $org->storagePrefix() !== 'org/' . $orgId . '/') {
            throw OrgContextException::invalid();
        }
    }

    private function requestedOrgId(Request $request): ?int
    {
        $raw = $this->headers->optional($request, self::ORG_HEADER);
        if ($raw === null) {
            return null;
        }
        if (
            preg_match('/\A[1-9][0-9]{0,18}\z/', $raw) !== 1
            || (strlen($raw) === 19 && strcmp($raw, (string) PHP_INT_MAX) > 0)
        ) {
            throw OrgContextException::invalid();
        }

        return (int) $raw;
    }

    private function appliesTo(Request $request): bool
    {
        if (strtoupper($request->method()) === 'OPTIONS') {
            return false;
        }
        $path = $request->path();
        if ($this->publicRoutes->has($request->method(), $path)) {
            return false;
        }
        if ($path !== self::V1_ROOT && !str_starts_with($path, self::V1_PREFIX)) {
            return false;
        }
        $operation = RouteMetadataRegistry::find($request->method(), $path);

        return $operation === null || $operation['permission_kind'] !== 'public';
    }

    private function reject(Request $request, OrgContextException $error): Response
    {
        $fields = [];
        foreach ($error->fields() as $field => $message) {
            $fields[$field] = [$message];
        }

        return $this->json->fromBody(new ErrorBody(
            $error->httpStatus(),
            $error->errorCode(),
            $error->getMessage(),
            $fields,
            $this->requestContexts->ensure($request)->requestId,
        ));
    }
}
