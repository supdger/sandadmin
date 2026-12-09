<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Module\Org\PasswordPolicyService;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 过期/强制改密会话的服务端业务路由门禁。认证器每次先同步过期标记；
 * 本中间件再按数据库现值放行改密与最小身份读取，其余业务路由 fail-closed。
 */
final class PasswordExpirationMiddleware implements MiddlewareInterface
{
    private const ALLOWED_PATHS = [
        '/api/admin/v1/me',
        '/api/admin/v1/auth/password-policy',
        '/api/admin/v1/auth/password/change',
    ];

    public function __construct(private readonly ?RequestContextStore $contexts = null)
    {
    }

    public function process(Request $request, callable $handler): Response
    {
        if (!$handler instanceof \Closure) {
            throw new \RuntimeException(ErrorText::detail('password_expired_gate_handler_invalid'));
        }
        $contexts = $this->contexts ?? new RequestContextStore();
        $requestId = $contexts->ensure($request)->requestId;
        $userId = $this->currentUserId($request, $contexts);
        if ($userId === null || !$this->mustChangePassword($userId) || $this->allowed($request->path())) {
            $response = $handler->__invoke($request);
            if (!$response instanceof Response) {
                throw new \RuntimeException(ErrorText::detail('password_expired_gate_response_invalid'));
            }

            return $response;
        }

        return (new JsonErrorResponse())->fromBody(new ErrorBody(
            403,
            ErrorCodeRegistry::PERMISSION_DENIED,
            ErrorText::detail('password_expired'),
            [],
            $requestId,
        ));
    }


    private function currentUserId(Request $request, RequestContextStore $contexts): ?int
    {
        $path = $request->path();
        if ($path !== '/api/admin/v1' && !str_starts_with($path, '/api/admin/v1/')) {
            return null;
        }
        $user = $contexts->get()?->user;
        if ($user !== null && ctype_digit($user->id)) {
            return (int) $user->id;
        }
        $kernel = BizKernel::fromWebman();
        $actor = $kernel?->principal->resolve($request);
        if ($actor === null || $actor->userId <= 0) {
            return null;
        }

        return $actor->userId;
    }

    private function allowed(string $path): bool
    {
        return in_array($path, self::ALLOWED_PATHS, true)
            || $path === '/api/admin/v1/auth/recovery'
            || str_starts_with($path, '/api/admin/v1/auth/recovery/');
    }

    private function mustChangePassword(int $userId): bool
    {
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            return true;
        }
        (new PasswordPolicyService($database->dbal()))->refreshExpiration($userId);
        $value = $database->dbal()->fetchOne(
            'SELECT must_change_password FROM sand_system_user WHERE id = :id AND delete_time IS NULL AND status = 1',
            ['id' => $userId],
        );

        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
