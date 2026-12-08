<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Domain\Security\GuardStore;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 数据库驱动的共享防爆破存储，复用既有 sand_system_auth_throttle，不新增表。
 * 每次失败是一条数据库原子 upsert：同一窗口内计数直接加一并按新计数推进
 * 冷却/锁定；并发事务由主键冲突串行化，不经过应用层先读后写。pair 映射到
 * 约束允许的 device 种类，窗口过期且阻断结束后下一次失败重新开一个窗口。
 */
final class DatabaseGuardStore implements GuardStore
{
    private ?SqlDialect $dialect = null;

    private int $writes = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly int $lockThreshold = 10,
        private readonly int $retentionSeconds = 86400,
    ) {
    }

    public function load(string $kind, string $subject): GuardSubject
    {
        $row = $this->connection->fetchAssociative($this->loadSql(), [
            'kind' => self::storageKind($kind),
            'hash' => $subject,
        ]);
        if ($row === false) {
            return GuardSubject::empty();
        }
        $failures = self::integer($row['failures'] ?? 0);
        $blockedUntil = self::integer($row['blocked_until'] ?? 0);

        return new GuardSubject(
            $failures,
            self::integer($row['first_failure'] ?? 0),
            self::integer($row['last_failure'] ?? 0),
            $blockedUntil,
            $this->phaseFor($kind, $failures, $blockedUntil),
        );
    }

    public function recordFailure(
        string $kind,
        string $subject,
        GuardPolicy $policy,
        bool $canLock,
        int $now,
        int $expiresAt,
    ): GuardSubject {
        $sql = $this->dialect()->isMysql()
            ? $this->incrementMysqlSql($policy, $canLock, $now)
            : $this->incrementPostgresqlSql($policy, $canLock, $now);
        $this->connection->executeStatement($sql, [
            'kind' => self::storageKind($kind),
            'hash' => $subject,
        ]);
        // 常驻进程没有后台清理器；每 128 次失败记账顺带删除已退役行，
        // 淘汰成本摊薄且数据库表不会随撞库账号无限增长。
        $this->writes++;
        if ($this->writes >= 128) {
            $this->writes = 0;
            $this->prune();
        }

        // MySQL 8.4 的 upsert 没有 RETURNING；写后读本连接结果。若另一并发
        // 写落在两句之间，读到的是更大的计数，安全方向只会更严格、不会漏放行。
        return $this->load($kind, $subject);
    }

    public function clear(string $kind, string $subject): void
    {
        $this->connection->delete('sand_system_auth_throttle', [
            'subject_kind' => self::storageKind($kind),
            'subject_hash' => $subject,
        ]);
    }

    public function prune(): int
    {
        $retention = max(1, $this->retentionSeconds);
        $sql = $this->dialect()->isMysql()
            ? 'DELETE FROM sand_system_auth_throttle'
                . ' WHERE last_failed_time < NOW() - INTERVAL ' . $retention . ' SECOND'
                . ' AND (locked_until_time IS NULL OR locked_until_time < NOW())'
            : 'DELETE FROM sand_system_auth_throttle'
                . ' WHERE last_failed_time < now() - make_interval(secs => ' . $retention . ')'
                . ' AND (locked_until_time IS NULL OR locked_until_time < now())';

        return (int) $this->connection->executeStatement($sql);
    }

    private function loadSql(): string
    {
        if ($this->dialect()->isMysql()) {
            return 'SELECT failed_count AS failures,'
                . ' UNIX_TIMESTAMP(first_failed_time) AS first_failure,'
                . ' UNIX_TIMESTAMP(last_failed_time) AS last_failure,'
                . ' COALESCE(UNIX_TIMESTAMP(locked_until_time), 0) AS blocked_until'
                . ' FROM sand_system_auth_throttle'
                . ' WHERE subject_kind = :kind AND subject_hash = :hash';
        }

        return 'SELECT failed_count AS failures,'
            . ' CAST(EXTRACT(EPOCH FROM first_failed_time) AS bigint) AS first_failure,'
            . ' CAST(EXTRACT(EPOCH FROM last_failed_time) AS bigint) AS last_failure,'
            . ' COALESCE(CAST(EXTRACT(EPOCH FROM locked_until_time) AS bigint), 0) AS blocked_until'
            . ' FROM sand_system_auth_throttle'
            . ' WHERE subject_kind = :kind AND subject_hash = :hash';
    }

    /** 时间与次数全是已验证 int，内联为数字字面量，没有注入面。 */
    private function incrementPostgresqlSql(GuardPolicy $policy, bool $canLock, int $now): string
    {
        $reset = 'EXTRACT(EPOCH FROM t.last_failed_time) <= ' . ($now - $policy->windowSeconds)
            . ' AND COALESCE(EXTRACT(EPOCH FROM t.locked_until_time), 0) <= ' . $now;
        $count = 'CASE WHEN ' . $reset . ' THEN 1 ELSE t.failed_count + 1 END';
        $initialBlocked = $this->blockedSql('1', $policy, $canLock, $now, false);
        $blocked = $this->blockedSql($count, $policy, $canLock, $now, false);

        return 'INSERT INTO sand_system_auth_throttle AS t'
            . ' (subject_kind, subject_hash, failed_count, first_failed_time, last_failed_time, locked_until_time)'
            . ' VALUES (:kind, :hash, 1, to_timestamp(' . $now . '), to_timestamp(' . $now . '), ' . $initialBlocked . ')'
            . ' ON CONFLICT (subject_kind, subject_hash) DO UPDATE SET'
            . ' failed_count = ' . $count . ','
            . ' first_failed_time = CASE WHEN ' . $reset . ' THEN to_timestamp(' . $now . ') ELSE t.first_failed_time END,'
            . ' last_failed_time = to_timestamp(' . $now . '),'
            . ' locked_until_time = ' . $blocked;
    }

    /**
     * MySQL 赋值按顺序读已更新列；failed_count 必须先写成新计数，后续
     * 冷却/锁定表达式直接消费它；last_failed_time 仍保持旧值供窗口重置判断。
     */
    private function incrementMysqlSql(GuardPolicy $policy, bool $canLock, int $now): string
    {
        $reset = 'UNIX_TIMESTAMP(last_failed_time) <= ' . ($now - $policy->windowSeconds)
            . ' AND COALESCE(UNIX_TIMESTAMP(locked_until_time), 0) <= ' . $now;
        $next = 'IF(' . $reset . ', 1, failed_count + 1)';
        $initialBlocked = $this->blockedSql('1', $policy, $canLock, $now, true);
        $blocked = $this->blockedSql('failed_count', $policy, $canLock, $now, true);

        return 'INSERT INTO sand_system_auth_throttle'
            . ' (subject_kind, subject_hash, failed_count, first_failed_time, last_failed_time, locked_until_time)'
            . ' VALUES (:kind, :hash, 1, FROM_UNIXTIME(' . $now . '), FROM_UNIXTIME(' . $now . '), ' . $initialBlocked . ')'
            . ' ON DUPLICATE KEY UPDATE'
            . ' failed_count = ' . $next . ','
            . ' first_failed_time = IF(' . $reset . ', FROM_UNIXTIME(' . $now . '), first_failed_time),'
            . ' locked_until_time = ' . $blocked . ','
            . ' last_failed_time = FROM_UNIXTIME(' . $now . ')';
    }

    /** @param string $countExpression 已内联整数政策组成的计数表达式 */
    private function blockedSql(string $countExpression, GuardPolicy $policy, bool $canLock, int $now, bool $mysql): string
    {
        $lockedAt = (string) ($now + $policy->lockSeconds);
        $exponent = 'LEAST(16, GREATEST(0, ' . $countExpression . ' - ' . $policy->failureThreshold . '))';
        $cooldown = 'LEAST(' . $policy->maxCooldownSeconds . ', ' . $policy->baseCooldownSeconds . ' * POWER(2, ' . $exponent . '))';
        $can = $canLock ? 1 : 0;

        return 'CASE'
            . ' WHEN ' . $can . ' = 1 AND ' . $countExpression . ' >= ' . $policy->lockThreshold
            . ' THEN ' . self::timestampSql($lockedAt, $mysql)
            . ' WHEN ' . $countExpression . ' >= ' . $policy->failureThreshold
            . ' THEN ' . self::timestampSql($now . ' + ' . $cooldown, $mysql)
            . ' ELSE NULL END';
    }

    private static function timestampSql(string $seconds, bool $mysql): string
    {
        return $mysql ? 'FROM_UNIXTIME(' . $seconds . ')' : 'to_timestamp(' . $seconds . ')';
    }

    private function phaseFor(string $kind, int $failures, int $blockedUntil): GuardPhase
    {
        if ($blockedUntil <= 0) {
            return GuardPhase::Clear;
        }

        return $kind === 'pair' && $failures >= max(1, $this->lockThreshold)
            ? GuardPhase::Locked
            : GuardPhase::Cooling;
    }

    private static function storageKind(string $kind): string
    {
        return $kind === 'pair' ? 'device' : $kind;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
