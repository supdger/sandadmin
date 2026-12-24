<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Db\SqlDialect;

/** 以数据库为权威复核网页申请：会话未撤销未过期、用户有效且授权版本未变化。 */
final readonly class DbalExecutionAuthorizer implements LifecycleExecutionAuthorizer
{
    public function __construct(private Connection $connection)
    {
    }

    public function authorizationError(LifecycleTask $task): ?string
    {
        if ($task->source === 'cli') {
            return null;
        }
        $sessionId = $task->sessionId;
        $userId = preg_match('/\A[0-9]+\z/', $task->actorRef) === 1 ? (int) $task->actorRef : 0;
        if ($sessionId === null || preg_match('/\A[0-9]+\z/', $sessionId) !== 1 || $userId <= 0 || $task->authzVersion <= 0) {
            return ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN;
        }
        try {
            $dialect = SqlDialect::fromConnection($this->connection);
            $adminIdle = $dialect->intervalExpression(SessionPolicy::adminIdleSeconds(), 'second');
            $normalIdle = $dialect->intervalExpression(SessionPolicy::normalIdleSeconds(), 'second');
            $absoluteLife = $dialect->intervalExpression(SessionPolicy::absoluteSeconds(), 'second');
            $row = $this->connection->fetchAssociative(
                'SELECT u.authz_version, u.is_super, u.status, u.delete_time, s.revoked_time, s.expire_time'
                . ' FROM sand_system_session s INNER JOIN sand_system_user u ON u.id = s.user_id'
                . ' WHERE s.id = :session_id AND u.id = :user_id AND s.revoked_time IS NULL'
                . ' AND s.expire_time > CURRENT_TIMESTAMP'
                . ' AND s.create_time > CURRENT_TIMESTAMP - ' . $absoluteLife
                . ' AND ('
                . ' ((u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $adminIdle . ')'
                . ' OR (NOT (u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $normalIdle . ')'
                . ' )'
                . ' AND u.status = 1 AND u.delete_time IS NULL LIMIT 1',
                ['session_id' => (int) $sessionId, 'user_id' => $userId],
            );
        } catch (\Throwable) {
            return ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN;
        }
        if (!is_array($row)) {
            return ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN;
        }
        $authz = is_numeric($row['authz_version'] ?? null) ? (int) $row['authz_version'] : 0;
        $super = filter_var($row['is_super'] ?? false, FILTER_VALIDATE_BOOL);
        if ($authz !== $task->authzVersion || !$super) {
            return ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN;
        }

        return null;
    }
}
