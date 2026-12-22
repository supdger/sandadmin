<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Stream;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Stream\StreamPermissionProbe;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Db\SqlDialect;

/** 宿主会话权限版本探针：按权威会话与用户表复核当前 authz_version，异常或失效一律撤权。 */
final readonly class AuthzStreamPermissionProbe implements StreamPermissionProbe
{
    public function __construct(private Connection $connection, private readonly string $sessionId)
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/', $sessionId) !== 1) {
            throw new \InvalidArgumentException('stream session id must be a positive integer string');
        }
    }

    public function authzVersion(string $subject): ?int
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/', $subject) !== 1) {
            return null;
        }
        try {
            $dialect = SqlDialect::fromConnection($this->connection);
            $adminIdle = $dialect->intervalExpression(SessionPolicy::adminIdleSeconds(), 'second');
            $normalIdle = $dialect->intervalExpression(SessionPolicy::normalIdleSeconds(), 'second');
            $absoluteLife = $dialect->intervalExpression(SessionPolicy::absoluteSeconds(), 'second');
            $value = $this->connection->fetchOne(
                'SELECT u.authz_version FROM sand_system_session s'
                . ' INNER JOIN sand_system_user u ON u.id = s.user_id'
                . ' WHERE s.id = :session_id AND s.user_id = :id'
                . ' AND s.revoked_time IS NULL'
                . ' AND s.expire_time > CURRENT_TIMESTAMP'
                . ' AND s.create_time > CURRENT_TIMESTAMP - ' . $absoluteLife
                . ' AND ('
                . ' ((u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $adminIdle . ')'
                . ' OR (NOT (u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $normalIdle . ')'
                . ' )'
                . ' AND u.status = 1 AND u.delete_time IS NULL AND u.must_change_password = FALSE',
                ['session_id' => (int) $this->sessionId, 'id' => (int) $subject],
            );
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }
}
