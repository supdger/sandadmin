<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Contract\Generated\RouteMetadataRegistry;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Exception\DomainException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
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
    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly RequestContextStore $contexts,
    ) {
    }

    public function process(Request $request, callable $handler): Response
    {
        if (!self::requiresAuthentication($request)) {
            return $this->downstream($request, $handler);
        }
        $requestId = $this->contexts->ensure($request)->requestId;

        try {
            $user = $this->authenticator->authenticate($this->credential($request));
        } catch (DomainException $error) {
            return $this->reject($request, $error);
        } catch (\Throwable) {
            return $this->reject($request, new UnauthenticatedException('认证服务暂不可用'));
        }
        $this->contexts->set(new RequestContext($user, $requestId));

        $response = $this->downstream($request, $handler);

        return $response->withHeader('X-Authz-Version', (string) $user->authzVersion);
    }

    /** 公开面只认契约生成的路由元数据；未登记的 v1 路径按受保护面 fail-closed。 */
    private static function requiresAuthentication(Request $request): bool
    {
        if (strtoupper($request->method()) === 'OPTIONS') {
            return false;
        }
        $path = $request->path();
        if (str_starts_with($path, '/api/dev/')) {
            return true;
        }
        if ($path !== '/api/admin/v1' && !str_starts_with($path, '/api/admin/v1/')) {
            return false;
        }
        $operation = RouteMetadataRegistry::find($request->method(), $path);

        return $operation === null || $operation['permission_kind'] !== 'public';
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
            $error->getMessage(),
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
