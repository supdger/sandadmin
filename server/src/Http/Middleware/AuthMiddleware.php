<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\RouteMetadataRegistry;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Exception\AuthUnavailableException;
use Sandadmin\Domain\Exception\DomainException;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Http\AuthPublicRoutes;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 校验 sandadmin_session 会话 Cookie 并写入 RequestContext。
 * 不保存用户、令牌或 request id 到实例属性；公开路由不挂本中间件。
 * request_id 由 RequestContextStore::ensure 统一解析，保证与全局
 * RequestContextMiddleware、错误响应里的编号一致。
 * 成功响应补 X-Authz-Version，供前端感知权限版本变化（api-conventions §4/§8）。
 */
final class AuthMiddleware implements MiddlewareInterface
{
    private readonly AuthPublicRoutes $publicRoutes;

    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly RequestContextStore $contexts,
        ?AuthPublicRoutes $publicRoutes = null,
        private readonly bool $enforcementEnabled = true,
    ) {
        $this->publicRoutes = $publicRoutes ?? new AuthPublicRoutes();
    }

    public function process(Request $request, callable $handler): Response
    {
        if (!$this->enforcementEnabled) {
            try {
                $user = $this->authenticateQuietly($request);
            } catch (\Throwable $error) {
                return $this->reject($request, new AuthUnavailableException(previous: $error))
                    ->withHeader('Retry-After', '5');
            }
            $response = $this->downstream($request, $handler);

            return $user === null ? $response : $response->withHeader('X-Authz-Version', (string) $user->authzVersion);
        }
        if (!$this->requiresAuthentication($request)) {
            return $this->downstream($request, $handler);
        }

        try {
            $user = $this->authenticate($request);
        } catch (DomainException $error) {
            return $this->reject($request, $error);
        } catch (\Throwable $error) {
            return $this->reject($request, new AuthUnavailableException(previous: $error))
                ->withHeader('Retry-After', '5');
        }

        $response = $this->downstream($request, $handler);

        return $response->withHeader('X-Authz-Version', (string) $user->authzVersion);
    }

    /** 分步启用期只把已有 Cookie 会话读进上下文；缺失或失效都不拦旧前端。 */
    private function authenticateQuietly(Request $request): ?\Sandadmin\Domain\Auth\AuthenticatedUser
    {
        try {
            return $this->authenticate($request);
        } catch (UnauthenticatedException|SessionExpiredException) {
            return null;
        }
    }

    private function authenticate(Request $request): \Sandadmin\Domain\Auth\AuthenticatedUser
    {
        $anonymous = $this->contexts->ensure($request);
        $credential = $this->credential($request);
        $user = $this->authenticator->authenticate($credential);
        $this->contexts->set(new RequestContext(
            $user,
            $anonymous->requestId,
            $anonymous->traceId,
            $anonymous->traceState,
            $anonymous->traceFlags,
            orgId: SingleOrgContext::DEFAULT_ORG_ID,
            credentialId: hash('sha256', $credential),
        ));

        return $user;
    }

    /** 公开面只认契约元数据或启动期显式登记；其余未登记 v1 路径按受保护面 fail-closed。 */
    private function requiresAuthentication(Request $request): bool
    {
        if (strtoupper($request->method()) === 'OPTIONS') {
            return false;
        }
        $path = $request->path();
        if ($this->publicRoutes->has($request->method(), $path)) {
            return false;
        }
        if (str_starts_with($path, '/api/dev/')) {
            return true;
        }
        if ($path !== '/api/admin/v1' && !str_starts_with($path, '/api/admin/v1/')) {
            return false;
        }
        $operation = RouteMetadataRegistry::find($request->method(), $path);
        if ($operation !== null) {
            return $operation['permission_kind'] !== 'public';
        }

        return true;
    }

    private function reject(Request $request, DomainException $error): Response
    {
        $fields = [];
        foreach ($error->fields() as $field => $message) {
            $fields[$field] = [$message];
        }

        return (new JsonErrorResponse())->fromBody(new ErrorBody(
            $error->httpStatus(),
            $error->errorCode(),
            $error->getMessage() === $error->errorCode() ? ErrorText::forCode($error->errorCode()) : $error->getMessage(),
            $fields,
            $this->contexts->ensure($request)->requestId,
        ));
    }

    private function downstream(Request $request, callable $handler): Response
    {
        $response = $handler($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException('鉴权中间件下游必须返回 Response');
        }

        return $response;
    }

    private function credential(Request $request): string
    {
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token)) {
            throw new UnauthenticatedException();
        }
        $token = trim($token);
        if ($token === '') {
            throw new UnauthenticatedException();
        }

        return $token;
    }
}
