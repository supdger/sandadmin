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
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;
use Sandadmin\Http\AuthPublicRoutes;
use Sandadmin\Infra\Auth\DevTokenAuthenticator;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Webman\Http\Request;
use support\Request as SupportRequest;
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

    private readonly ?TenantContextProviderInterface $orgProvider;

    public function __construct(
        private readonly Authenticator $authenticator,
        private readonly RequestContextStore $contexts,
        ?AuthPublicRoutes $publicRoutes = null,
        private readonly bool $enforcementEnabled = true,
        ?TenantContextProviderInterface $orgProvider = null,
    ) {
        $this->publicRoutes = $publicRoutes ?? new AuthPublicRoutes();
        $this->orgProvider = $orgProvider;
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
        if ($credential !== null) {
            $user = $this->authenticator->authenticate($credential);
        } else {
            $bearer = $this->bearer($request);
            // 公开健康/找回等路由上的第三方 Bearer（例如指标抓取令牌）不是后台身份，
            // 分步启用期不能为了它触碰认证库，更不能把无库验收环境打成 503。
            if ($bearer === null || !$this->requiresAuthentication($request) || preg_match('/^[0-9a-f]{64}$/', $bearer) !== 1) {
                throw new UnauthenticatedException();
            }
            $database = ProcessDatabase::fromWebman();
            if (!$database instanceof ProcessDatabase) {
                throw new \RuntimeException('dev auth database unavailable');
            }
            if (!$request instanceof SupportRequest || !class_exists(DevTokenAuthenticator::class)) {
                throw new UnauthenticatedException();
            }
            $user = (new DevTokenAuthenticator($database->dbal()))->authenticate($request, $bearer);
            $credential = $bearer;
        }
        if (!$this->orgProvider instanceof TenantContextProviderInterface) {
            throw OrgContextException::unavailable();
        }
        $org = $this->orgProvider->resolveOrg(new OrgResolutionInput(
            $this->requestedOrgId($request),
            $user->id,
            $anonymous->requestId,
        ));
        $orgId = $org->orgId();
        if ($orgId === null) {
            throw OrgContextException::required();
        }
        $this->contexts->set(new RequestContext(
            $user,
            $anonymous->requestId,
            $anonymous->traceId,
            $anonymous->traceState,
            $anonymous->traceFlags,
            orgId: $orgId,
            credentialId: hash('sha256', $credential),
        ));

        return $user;
    }

    private function requestedOrgId(Request $request): ?int
    {
        $raw = $request->header('x-org-id');
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $raw = trim($raw);
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $raw) !== 1) {
            throw OrgContextException::invalid();
        }

        return (int) $raw;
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

    private function credential(Request $request): ?string
    {
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token) || trim($token) === '') {
            return null;
        }

        return trim($token);
    }

    private function bearer(Request $request): ?string
    {
        $header = $request->header('authorization');
        if (!is_string($header) || !str_starts_with(strtolower($header), 'bearer ')) {
            return null;
        }
        $token = trim(substr($header, 7));

        return $token === '' ? null : $token;
    }
}
