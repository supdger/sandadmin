<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Security\RateLimitDecision;
use Sandadmin\Domain\Security\RateLimitStore;

/**
 * 数据库驱动的共享固定窗口限流。复用既有 sand_system_auth_throttle，
 * 不新增编号表；subject 在哈希前带 rate-limit 命名空间，避免与登录失败
 * 计数键混用。单条 upsert 原子完成窗口重置与计数，兼容当前复合主键结构。
 */
final class DatabaseLimitStore implements RateLimitStore
{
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
        $count = is_numeric($row['failed_count'] ?? null) ? (int) $row['failed_count'] : 0;
        $windowStart = is_numeric($row['window_start_epoch'] ?? null) ? (int) $row['window_start_epoch'] : 0;
        $now = is_numeric($row['now_epoch'] ?? null) ? (int) $row['now_epoch'] : time();
        $retryAfter = max(1, $windowStart + $windowSeconds - $now);

        return new RateLimitDecision($count <= $limit, $count <= $limit ? 0 : $retryAfter);
    }
}
