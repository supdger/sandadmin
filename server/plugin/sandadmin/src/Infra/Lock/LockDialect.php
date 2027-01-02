<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * 锁与缓存表的方言 SQL：只支持 PostgreSQL 15+ 与 MySQL 8.4+。
 * 数据库时间、行锁、咨询锁与 TTL 清理批删除的两库差异集中在这一处。
 */
enum LockDialect: string
{
    case Postgres = 'postgres';
    case Mysql = 'mysql';

    public static function fromConnection(Connection $conn): self
    {
        return self::fromPlatform($conn->getDatabasePlatform());
    }

    public static function fromPlatform(AbstractPlatform $platform): self
    {
        if ($platform instanceof PostgreSQLPlatform) {
            return self::Postgres;
        }
        if ($platform instanceof MariaDBPlatform) {
            throw new \InvalidArgumentException('锁表只支持 PostgreSQL 15+ 与 MySQL 8.4+，MariaDB 不在支持范围');
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            return self::Mysql;
        }

        throw new \InvalidArgumentException('锁表只支持 PostgreSQL 15+ 与 MySQL 8.4+，当前平台不受支持：' . $platform::class);
    }

    /** 主库实时时间查询：锁住行之后重采，杜绝用应用时钟算租约截止。 */
    public function nowSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT clock_timestamp()',
            self::Mysql => 'SELECT UTC_TIMESTAMP(3)',
        };
    }

    /** 锁表插入占位行：冲突时不动既有行，随后在同一事务里 SELECT FOR UPDATE。 */
    public function lockInsertPlaceholderSql(): string
    {
        if ($this === self::Postgres) {
            return 'INSERT INTO sand_system_lock (lock_key, fence_token, create_time, update_time)'
                . ' VALUES (:lock_key, 0, :now_time, :now_time) ON CONFLICT (lock_key) DO NOTHING';
        }

        return 'INSERT IGNORE INTO sand_system_lock (lock_key, fence_token, create_time, update_time)'
            . ' VALUES (:lock_key, 0, :now_time, :now_time)';
    }

    /**
     * 续租会话的等待上限：持锁方崩溃时及时放弃等待，不与它的会话互相拖住。
     *
     * @return list<string>
     */
    public function waitLimitSql(): array
    {
        return match ($this) {
            self::Postgres => ["SET lock_timeout = '3s'", "SET statement_timeout = '5s'"],
            self::Mysql => ['SET SESSION innodb_lock_wait_timeout = 3', 'SET SESSION lock_wait_timeout = 3'],
        };
    }

    public function selectForUpdateSql(): string
    {
        return 'SELECT id, owner_id, lease_token, expire_time, fence_token'
            . ' FROM sand_system_lock WHERE lock_key = :lock_key FOR UPDATE';
        // PG 与 MySQL 行锁同为 FOR UPDATE；两库都不允许对它加 NOWAIT——
        // 已知忙要靠先读状态判定，行锁等待本身是 fencing 语义的一部分。
    }

    /** 缓存点查带语句级时间预算：PG 由调用侧先 SET LOCAL，MySQL 用优化器 hint。 */
    public function cacheSelectSql(): string
    {
        $hint = $this === self::Mysql ? '/*+ MAX_EXECUTION_TIME(200) */ ' : '';

        return 'SELECT ' . $hint . 'id, cache_key, payload, expire_time'
            . ' FROM sand_system_cache WHERE cache_key IN (:keys) AND expire_time > ' . $this->nowExpression();
    }

    /** 数据库当前时间表达式：直接拼进 WHERE，让到期判定只用数据库时间。 */
    public function nowExpression(): string
    {
        return match ($this) {
            self::Postgres => 'clock_timestamp()',
            self::Mysql => 'UTC_TIMESTAMP(3)',
        };
    }

    /**
     * TTL 清理批删除：PG 用排序锁定的 CTE 候选批再 DELETE ... USING；
     * MySQL 单表 DELETE 支持 ORDER BY + LIMIT。候选批 200 行由占位符上限固定。
     */
    public function cacheDeleteExpiredSql(int $batchSize): string
    {
        if ($this === self::Postgres) {
            return 'WITH candidates AS ('
                . 'SELECT id FROM sand_system_cache WHERE expire_time <= :cutoff'
                . ' ORDER BY expire_time, id LIMIT ' . $batchSize . ' FOR UPDATE'
                . ') DELETE FROM sand_system_cache USING candidates'
                . ' WHERE sand_system_cache.id = candidates.id';
        }

        return 'DELETE FROM sand_system_cache WHERE expire_time <= :cutoff'
            . ' ORDER BY expire_time, id LIMIT ' . $batchSize;
    }

    public function advisoryAcquireSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT pg_try_advisory_lock(:key)',
            self::Mysql => 'SELECT GET_LOCK(:name, 0)',
        };
    }

    public function advisoryReleaseSql(): string
    {
        return match ($this) {
            self::Postgres => 'SELECT pg_advisory_unlock(:key)',
            self::Mysql => 'SELECT RELEASE_LOCK(:name)',
        };
    }

    /**
     * 咨询锁键：从目标、用途与独立前缀散列，避开 MigrationLock 的
     * sandadmin:migration-lock 名字空间。PG 取 60 位以内正数，MySQL 限 64 字符。
     */
    public function advisoryKey(LockResource $resource, string $target): int|string
    {
        $seed = 'sandadmin:advisory:' . $target . ':' . $resource->key();
        if ($this === self::Postgres) {
            return (int) hexdec(substr(hash('sha256', $seed), 0, 15));
        }
        $name = $seed;
        if (strlen($name) > 64) {
            $name = substr($seed, 0, 40) . ':' . substr(hash('sha256', $seed), 0, 16);
        }

        return $name;
    }
}
