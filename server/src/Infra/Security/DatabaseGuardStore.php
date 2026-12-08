<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardStore;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 数据库驱动的共享防爆破存储，复用既有 sand_system_auth_throttle，不新增表。
 * 主体传入前已按 login-guard 命名空间哈希；pair 映射到约束允许的 device 种类，
 * 不会因种类复用与固定窗口限流键相撞。upsert 只让失败数、最后失败时间和阻断
 * 截止时间单调前进；同一窗口内并发写各自增加一次失败数，攻击者无法借
 * 竞态压低或重置计数。窗口重置时才整行替换为新状态。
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

    public function save(string $kind, string $subject, GuardSubject $state, int $expiresAt): void
    {
        if ($state->failures === 0 && $state->blockedUntil === 0) {
            $this->clear($kind, $subject);

            return;
        }
        $sql = $this->dialect()->isMysql()
            ? $this->saveMysqlSql($state)
            : $this->savePostgresqlSql($state);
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
    private function savePostgresqlSql(GuardSubject $state): string
    {
        $blocked = $state->blockedUntil;
        $insertBlocked = $blocked > 0 ? 'to_timestamp(' . $blocked . ')' : 'NULL';

        return 'INSERT INTO sand_system_auth_throttle AS t'
            . ' (subject_kind, subject_hash, failed_count, first_failed_time, last_failed_time, locked_until_time)'
            . ' VALUES (:kind, :hash, ' . $state->failures
            . ', to_timestamp(' . $state->firstFailure . '), to_timestamp(' . $state->lastFailure . '), ' . $insertBlocked . ')'
            . ' ON CONFLICT (subject_kind, subject_hash) DO UPDATE SET'
            . ' failed_count = CASE'
            . ' WHEN ' . $state->firstFailure . ' > EXTRACT(EPOCH FROM t.last_failed_time) THEN ' . $state->failures
            . ' ELSE t.failed_count + GREATEST(1, ' . $state->failures . ' - t.failed_count) END,'
            . ' first_failed_time = CASE'
            . ' WHEN ' . $state->firstFailure . ' > EXTRACT(EPOCH FROM t.last_failed_time) THEN to_timestamp(' . $state->firstFailure . ')'
            . ' ELSE LEAST(t.first_failed_time, to_timestamp(' . $state->firstFailure . ')) END,'
            . ' locked_until_time = CASE'
            . ' WHEN ' . $state->firstFailure . ' > EXTRACT(EPOCH FROM t.last_failed_time) THEN ' . $insertBlocked
            . ' WHEN COALESCE(EXTRACT(EPOCH FROM t.locked_until_time), 0) >= ' . $blocked . ' THEN t.locked_until_time'
            . ' WHEN ' . $blocked . ' > 0 THEN to_timestamp(' . $blocked . ')'
            . ' ELSE NULL END,'
            . ' last_failed_time = GREATEST(t.last_failed_time, to_timestamp(' . $state->lastFailure . '))';
    }

    /** MySQL 赋值按顺序读旧列；locked_until 必须排在 last_failed_time 前赋值。 */
    private function saveMysqlSql(GuardSubject $state): string
    {
        $blocked = $state->blockedUntil;
        $insertBlocked = $blocked > 0 ? 'FROM_UNIXTIME(' . $blocked . ')' : 'NULL';
        $reset = $state->firstFailure . ' > UNIX_TIMESTAMP(last_failed_time)';

        return 'INSERT INTO sand_system_auth_throttle'
            . ' (subject_kind, subject_hash, failed_count, first_failed_time, last_failed_time, locked_until_time)'
            . ' VALUES (:kind, :hash, ' . $state->failures
            . ', FROM_UNIXTIME(' . $state->firstFailure . '), FROM_UNIXTIME(' . $state->lastFailure . '), ' . $insertBlocked . ')'
            . ' ON DUPLICATE KEY UPDATE'
            . ' failed_count = IF(' . $reset . ', ' . $state->failures . ', failed_count + GREATEST(1, ' . $state->failures . ' - failed_count)),'
            . ' first_failed_time = IF(' . $reset . ', FROM_UNIXTIME(' . $state->firstFailure . '),'
            . ' LEAST(first_failed_time, FROM_UNIXTIME(' . $state->firstFailure . '))),'
            . ' locked_until_time = IF(' . $reset . ', ' . $insertBlocked . ','
            . ' IF(COALESCE(UNIX_TIMESTAMP(locked_until_time), 0) >= ' . $blocked . ', locked_until_time,'
            . ' IF(' . $blocked . ' > 0, FROM_UNIXTIME(' . $blocked . '), NULL))),'
            . ' last_failed_time = GREATEST(last_failed_time, FROM_UNIXTIME(' . $state->lastFailure . '))';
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
