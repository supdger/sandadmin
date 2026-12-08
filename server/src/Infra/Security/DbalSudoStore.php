<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Security\RateLimitDecision;
use Sandadmin\Domain\Security\SudoStore;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * sand_system_session.sudo_until_time 的进程安全 DBAL 实现；字段来自独立候选迁移。
 * 每次操作经 ProcessDatabase 取当前连接，断线重建后不会按住旧 PDO 不放。
 */
final class DbalSudoStore implements SudoStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(private readonly ProcessDatabase $database)
    {
    }

    public function findPasswordHash(int $userId): ?string
    {
        $hash = $this->dbal()->fetchOne(
            'SELECT password_hash FROM sand_system_user'
            . ' WHERE id = :id AND status = 1 AND delete_time IS NULL',
            ['id' => $userId],
        );

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    public function isSudoActive(int $userId, int $sessionId, \DateTimeImmutable $now): bool
    {
        $nowSql = $this->dialect()->formatTime($now);
        $found = $this->dbal()->fetchOne(
            'SELECT 1 FROM sand_system_session'
            . ' WHERE id = :session_id AND user_id = :user_id'
            . ' AND revoked_time IS NULL AND expire_time > :expire_floor'
            . " AND sudo_scope = 'general' AND sudo_until_time IS NOT NULL AND sudo_until_time > :sudo_floor"
            . ' LIMIT 1',
            [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'expire_floor' => $nowSql,
                'sudo_floor' => $nowSql,
            ],
        );

        return $found !== false;
    }

    public function grantSudo(int $userId, int $sessionId, \DateTimeImmutable $until, \DateTimeImmutable $now, string $scope): bool
    {
        $nowSql = $this->dialect()->formatTime($now);
        $changed = $this->dbal()->executeStatement(
            'UPDATE sand_system_session SET sudo_until_time = :until, sudo_scope = :scope'
            . ' WHERE id = :session_id AND user_id = :user_id'
            . ' AND revoked_time IS NULL AND expire_time > :now',
            [
                'until' => $this->dialect()->formatTime($until),
                'scope' => $scope,
                'session_id' => $sessionId,
                'user_id' => $userId,
                'now' => $nowSql,
            ],
        );
        if ($changed > 0) {
            return true;
        }

        // MySQL 对「同一秒内重复写入相同窗口值」可能报告 0 行变更；
        // 这不等于会话失效，需按匹配条件回读确认。
        return $this->sessionValid($userId, $sessionId, $nowSql);
    }

    public function isRebindActive(int $userId, int $sessionId, \DateTimeImmutable $now): bool
    {
        $nowSql = $this->dialect()->formatTime($now);
        $found = $this->dbal()->fetchOne(
            'SELECT 1 FROM sand_system_session'
            . ' WHERE id = :session_id AND user_id = :user_id'
            . ' AND revoked_time IS NULL AND expire_time > :expire_floor'
            . " AND sudo_scope = 'mfa_rebind' AND sudo_until_time IS NOT NULL AND sudo_until_time > :sudo_floor"
            . ' LIMIT 1',
            [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'expire_floor' => $nowSql,
                'sudo_floor' => $nowSql,
            ],
        );

        return $found !== false;
    }

    public function hitVerificationThrottle(int $userId, int $limit, int $windowSeconds): RateLimitDecision
    {
        return (new DatabaseLimitStore($this->dbal()))->hit('account', 'sudo|user:' . $userId, $limit, $windowSeconds);
    }

    private function sessionValid(int $userId, int $sessionId, string $nowSql): bool
    {
        $found = $this->dbal()->fetchOne(
            'SELECT 1 FROM sand_system_session'
            . ' WHERE id = :session_id AND user_id = :user_id'
            . ' AND revoked_time IS NULL AND expire_time > :now'
            . ' LIMIT 1',
            [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'now' => $nowSql,
            ],
        );

        return $found !== false;
    }

    private function dbal(): Connection
    {
        return $this->database->dbal();
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->dbal());
    }
}
