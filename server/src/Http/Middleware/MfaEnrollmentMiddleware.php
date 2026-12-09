<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\ProcessDatabase;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 强制双因素账号的受限会话门禁。mfa_enroll 会话只能读取最小身份、
 * 改密和完成绑定；其余业务路由在服务端 fail-closed，不靠前端跳转守权。
 */
final class MfaEnrollmentMiddleware implements MiddlewareInterface
{
    private const ALLOWED_PATHS = [
        '/api/admin/v1/me',
        '/api/admin/v1/me/profile',
        '/api/admin/v1/me/mfa',
        '/api/admin/v1/me/mfa/enrollments',
        '/api/admin/v1/me/mfa/enrollments/confirm',
        '/api/admin/v1/auth/password-policy',
        '/api/admin/v1/auth/password/change',
    ];

    public function __construct(
        private readonly ?RequestContextStore $contexts = null,
        private readonly ?ProcessDatabase $database = null,
    ) {
    }

    public function process(Request $request, callable $handler): Response
    {
        if (!$handler instanceof \Closure) {
            throw new \RuntimeException(ErrorText::detail('mfa_gate_handler_invalid'));
        }
        $contexts = $this->contexts ?? new RequestContextStore();
        $requestId = $contexts->ensure($request)->requestId;
        if (!$this->restricted($request, $contexts)) {
            $response = $handler->__invoke($request);
            if (!$response instanceof Response) {
                throw new \RuntimeException(ErrorText::detail('mfa_gate_response_invalid'));
            }

            return $response;
        }

        return (new JsonErrorResponse())->fromBody(new ErrorBody(
            403,
            ErrorCodeRegistry::MFA_ENROLLMENT_REQUIRED,
            ErrorText::forCode(ErrorCodeRegistry::MFA_ENROLLMENT_REQUIRED),
            [],
            $requestId,
        ));
    }

    private function restricted(Request $request, RequestContextStore $contexts): bool
    {
        $path = $request->path();
        if (in_array($path, self::ALLOWED_PATHS, true)) {
            return false;
        }
        if ($path !== '/api/admin/v1' && !str_starts_with($path, '/api/admin/v1/')) {
            return false;
        }
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/', trim($token)) !== 1) {
            return false;
        }
        $database = $this->database ?? ProcessDatabase::fromWebman();
        if ($database === null) {
            return true;
        }
        $scope = $database->dbal()->fetchOne(
            'SELECT access_scope FROM sand_system_session WHERE token_hash = :hash AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['hash' => hash('sha256', trim($token))],
        );

        return $scope === 'mfa_enroll';
    }
}
