<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Security\RateLimitDecision;
use Sandadmin\Domain\Security\RateLimitStore;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 数据库驱动的共享固定窗口限流。复用既有 sand_system_auth_throttle，
 * 不新增编号表；subject 在哈希前带 rate-limit 命名空间，避免与登录失败
 * 计数键混用。单条 upsert 原子完成窗口重置与计数，兼容当前复合主键结构。
 */
final class DatabaseLimitStore implements RateLimitStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function hit(string $kind, string $subject, int $limit, int $windowSeconds): RateLimitDecision
    {
        if (!in_array($kind, ['account', 'device', 'ip'], true)) {
            throw new \InvalidArgumentException('限流主体类型不正确');
        }
        if ($limit <= 0 || $windowSeconds <= 0) {
            return new RateLimitDecision(false, 1);
        }
        $hash = hash('sha256', 'rate-limit|' . $kind . '|' . $subject);
        $row = $this->dialect()->isMysql()
            ? $this->hitMysqlRow($kind, $hash, $windowSeconds)
            : $this->hitPostgresqlRow($kind, $hash, $windowSeconds);
        $count = is_numeric($row['failed_count'] ?? null) ? (int) $row['failed_count'] : 0;
        $windowStart = is_numeric($row['window_start_epoch'] ?? null) ? (int) $row['window_start_epoch'] : 0;
        $now = is_numeric($row['now_epoch'] ?? null) ? (int) $row['now_epoch'] : time();
        $retryAfter = max(1, $windowStart + $windowSeconds - $now);

        return new RateLimitDecision($count <= $limit, $count <= $limit ? 0 : $retryAfter);
    }

    /**
     * PG 单条 upsert + RETURNING：窗口重置判断、计数、读回在同一原子语句内完成。
     *
     * @return array<string, mixed>
     */
    private function hitPostgresqlRow(string $kind, string $hash, int $windowSeconds): array
    {
        $row = $this->connection->fetchAssociative(
            'INSERT INTO sand_system_auth_throttle AS t'
            . ' (subject_kind, subject_hash, failed_count, first_failed_time, last_failed_time, locked_until_time)'
            . ' VALUES (:kind, :hash, 1, now(), now(), NULL)'
            . ' ON CONFLICT (subject_kind, subject_hash) DO UPDATE SET'
            . ' last_failed_time = now(),'
            . ' failed_count = CASE'
            . ' WHEN t.first_failed_time <= now() - make_interval(secs => :window) THEN 1'
            . ' ELSE t.failed_count + 1 END,'
            . ' first_failed_time = CASE'
            . ' WHEN t.first_failed_time <= now() - make_interval(secs => :window) THEN now()'
            . ' ELSE t.first_failed_time END,'
            . ' locked_until_time = CASE'
            . ' WHEN t.first_failed_time <= now() - make_interval(secs => :window) THEN NULL'
            . ' ELSE t.locked_until_time END'
            . ' RETURNING failed_count,'
            . ' CAST(EXTRACT(EPOCH FROM first_failed_time) AS bigint) AS window_start_epoch,'
            . ' CAST(EXTRACT(EPOCH FROM now()) AS bigint) AS now_epoch',
            [
                'kind' => $kind,
                'hash' => $hash,
                'window' => $windowSeconds,
            ],
        );
        if ($row === false) {
            throw new \RuntimeException('限流计数写入没有返回结果');
        }

        return $row;
    }

    /**
     * MySQL 无 RETURNING：upsert 原子完成窗口重置与计数，随后同事务外读回。
     * 读回与更新之间可能被并发请求再次自增，读到的计数只会偏大（限流更严），
     * 窗口被并发重置时读到 count=1 属可接受的宽松语义；并发计数正确性由
     * upsert 单语句原子性保证。ON DUPLICATE KEY UPDATE 按书写顺序逐列赋值，
     * 引用尚未重赋的 first_failed_time 读到的都是旧值，所以 locked_until_time
     * 必须排在 first_failed_time 之前赋值。
     *
     * @return array<string, mixed>
     */
    private function hitMysqlRow(string $kind, string $hash, int $windowSeconds): array
    {
        // $windowSeconds 是 int 类型参数，内联为字面量没有注入面；
        // MySQL 预处理语句对 INTERVAL 内占位符的支持不一致，不绑参。
        $interval = 'INTERVAL ' . $windowSeconds . ' SECOND';
        $this->connection->executeStatement(
            'INSERT INTO sand_system_auth_throttle'
            . ' (subject_kind, subject_hash, failed_count, first_failed_time, last_failed_time, locked_until_time)'
            . ' VALUES (:kind, :hash, 1, NOW(), NOW(), NULL)'
            // 不带行别名：UPDATE 子句不引用插入值，别名的存在反而让未限定列名歧义
            . ' ON DUPLICATE KEY UPDATE'
            . ' last_failed_time = NOW(),'
            . ' failed_count = IF(first_failed_time <= NOW() - ' . $interval . ', 1, failed_count + 1),'
            . ' locked_until_time = IF(first_failed_time <= NOW() - ' . $interval . ', NULL, locked_until_time),'
            . ' first_failed_time = IF(first_failed_time <= NOW() - ' . $interval . ', NOW(), first_failed_time)',
            [
                'kind' => $kind,
                'hash' => $hash,
            ],
        );
        $row = $this->connection->fetchAssociative(
            'SELECT failed_count,'
            . ' UNIX_TIMESTAMP(first_failed_time) AS window_start_epoch,'
            . ' UNIX_TIMESTAMP(NOW()) AS now_epoch'
            . ' FROM sand_system_auth_throttle'
            . ' WHERE subject_kind = :kind AND subject_hash = :hash',
            [
                'kind' => $kind,
                'hash' => $hash,
            ],
        );
        if ($row === false) {
            throw new \RuntimeException('限流计数写入没有返回结果');
        }

        return $row;
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
