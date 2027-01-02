<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\SessionAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;

/** 按 sand_system_session 与 sand_system_user 现状核对网页申请授权；会话有效口径与登录校验同源。 */
final readonly class SessionLifecycleAuthorization implements LifecycleAuthorization
{
    public function __construct(private Connection $connection)
    {
    }

    public function snapshot(int $userId, int $sessionId): ?array
    {
        $version = $this->connection->fetchOne(
            'SELECT u.authz_version FROM sand_system_session s'
            . ' INNER JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.id = :session_id AND s.user_id = :user_id AND u.is_super'
            . SessionAuthenticator::activeConditions(SqlDialect::fromConnection($this->connection)),
            ['session_id' => $sessionId, 'user_id' => $userId],
        );

        return is_numeric($version)
            ? ['user_id' => $userId, 'session_id' => $sessionId, 'authz_version' => (int) $version]
            : null;
    }

    public function permits(LifecycleTask $task): bool
    {
        $granted = $task->payload['authorization'] ?? null;
        if (!is_array($granted) || !is_int($granted['user_id'] ?? null) || !is_int($granted['session_id'] ?? null)
            || $task->actorRef !== 'user:' . $granted['user_id']) {
            return false;
        }
        $current = $this->snapshot($granted['user_id'], $granted['session_id']);

        return $current !== null && $current['authz_version'] === ($granted['authz_version'] ?? null);
    }
}
