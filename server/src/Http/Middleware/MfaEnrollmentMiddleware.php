<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Doctrine\DBAL\ArrayParameterType;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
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
        $row = $database->dbal()->fetchAssociative(
            'SELECT s.user_id, s.access_scope,'
            . ' (u.is_super OR EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role aur'
            . ' JOIN sand_system_role ar ON ar.id = aur.role_id AND ar.status = 1'
            . ' JOIN sand_system_role_permission arp ON arp.role_id = ar.id'
            . ' WHERE aur.user_id = u.id AND arp.permission_code IN (:admin_codes)'
            . ' )) AS effective_admin,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = u.id AND r.status = 1 AND r.must_enroll_mfa'
            . ' ) AS role_requires_mfa,'
            . ' EXISTS ('
            . ' SELECT 1 FROM sand_system_mfa_credential mc'
            . ' WHERE mc.user_id = u.id AND mc.confirmed_time IS NOT NULL'
            . ' ) AS has_mfa'
            . ' FROM sand_system_session s'
            . ' JOIN sand_system_user u ON u.id = s.user_id AND u.status = 1 AND u.delete_time IS NULL'
            . ' WHERE s.token_hash = :hash AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP',
            ['hash' => hash('sha256', trim($token)), 'admin_codes' => PermissionRegistry::ADMIN_CODES],
            ['admin_codes' => ArrayParameterType::STRING],
        );
        if (!is_array($row)) {
            return false;
        }
        $required = self::truthy($row['effective_admin'] ?? null) || self::truthy($row['role_requires_mfa'] ?? null);
        $hasMfa = self::truthy($row['has_mfa'] ?? null);
        $userId = is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : 0;
        if ($required && !$hasMfa && $userId > 0 && ($row['access_scope'] ?? null) !== 'mfa_enroll') {
            // 权限升级后旧会话不能继续按 general 使用；只降级不删除，完成绑定的
            // 那一条会话随后由确认事务单独提升，其他设备仍受限。
            $database->dbal()->executeStatement(
                "UPDATE sand_system_session SET access_scope = 'mfa_enroll'"
                . ' WHERE user_id = :user_id AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                ['user_id' => $userId],
            );

            return true;
        }

        return ($row['access_scope'] ?? null) === 'mfa_enroll';
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
