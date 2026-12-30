<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * sand_system_session 数据库会话校验；只存令牌摘要，成功时刷新活跃时间。
 * 吊销必须立即生效：全部读写强一致走主库，副本滞后不许把已吊销会话判活。
 * 生产装配传入主库绑定连接；万一拿到主从路由连接，退化为主库粘滞——
 * 心跳写本身就会把该连接钉到主库，提前粘滞不扩大影响面。
 */
final readonly class SessionAuthenticator implements Authenticator
{
    public function __construct(private Connection $connection)
    {
    }

    public function authenticate(string $token): AuthenticatedUser
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            throw new UnauthenticatedException();
        }
        if ($this->connection instanceof PrimaryReadReplicaConnection) {
            $this->connection->ensureConnectedToPrimary();
        }
        $hash = hash('sha256', $token);
        $exists = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_session WHERE token_hash = :token_hash LIMIT 1',
            ['token_hash' => $hash],
        );
        if ($exists === false || $exists === null) {
            throw new UnauthenticatedException();
        }

        $row = $this->connection->fetchAssociative(
            'SELECT s.id AS session_id, u.id AS user_id, u.authz_version'
            . ' FROM sand_system_session s'
            . ' INNER JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :token_hash'
            . self::activeConditions(SqlDialect::fromConnection($this->connection))
            . ' LIMIT 1',
            ['token_hash' => $hash],
        );
        if (!is_array($row)) {
            throw new SessionExpiredException();
        }
        $userId = self::positiveInt($row['user_id'] ?? null);
        $authzVersion = self::positiveInt($row['authz_version'] ?? null);
        $sessionId = self::positiveInt($row['session_id'] ?? null);
        if ($userId === null || $authzVersion === null || $sessionId === null) {
            throw new UnauthenticatedException();
        }
        $affected = $this->connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND revoked_time IS NULL',
            ['id' => $sessionId],
        );
        if ((int) $affected === 0) {
            // MySQL 受影响行数只计真实变化的行：同秒并发心跳写入同一秒值也算 0 行。
            // 0 行必须按主库现况仲裁——行已吊销才拒绝；行仍存活说明活跃时间
            // 本就是当前秒，心跳写与不写都不改变会话状态。
            $alive = $this->connection->fetchOne(
                'SELECT 1 FROM sand_system_session WHERE id = :id AND revoked_time IS NULL LIMIT 1',
                ['id' => $sessionId],
            );
            if ($alive === false || $alive === null) {
                throw new SessionExpiredException();
            }
        }

        return new AuthenticatedUser((string) $userId, $authzVersion, $sessionId);
    }

    /** 会话（别名 s）与账号（别名 u）当前有效的唯一判定口径，拼在 WHERE 之后。 */
    public static function activeConditions(SqlDialect $dialect): string
    {
        $adminIdle = $dialect->intervalExpression(SessionPolicy::adminIdleSeconds(), 'second');
        $normalIdle = $dialect->intervalExpression(SessionPolicy::normalIdleSeconds(), 'second');
        $absoluteLife = $dialect->intervalExpression(SessionPolicy::absoluteSeconds(), 'second');

        return ' AND s.revoked_time IS NULL'
            . ' AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND s.create_time > CURRENT_TIMESTAMP - ' . $absoluteLife
            . ' AND ('
            . ' ((u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $adminIdle . ')'
            . ' OR (NOT (u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $normalIdle . ')'
            . ' )'
            . ' AND u.status = 1'
            . ' AND u.delete_time IS NULL';
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return null;
        }
        $number = (int) $value;

        return $number > 0 ? $number : null;
    }
}
