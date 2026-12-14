<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Lock\LockDialect;

/**
 * DB 缓存副本读写：只服务白名单预热数据的故障兜底点查与维护写入。
 * 点查带语句级时间预算（PG SET LOCAL statement_timeout=200，MySQL
 * MAX_EXECUTION_TIME(200) hint），到期判定只用数据库时间；本类没有也不得有
 * 源表加载逻辑——缓存是可丢弃副本，DB 表只是另一层副本。
 * 不用 final：集成/单元测试以子类替换行源，生产路径不依赖多态。
 */
class DatabaseCacheStore
{
    private readonly LockDialect $dialect;

    public function __construct(private readonly Connection $conn)
    {
        $this->dialect = LockDialect::fromConnection($conn);
    }

    /**
     * 摘要点查：一次取数据键与激活哨兵两行，未过期才返回。
     * 返回形状 digest hex => row；查询失败抛异常，由调用方折算 unavailable。
     *
     * @param list<string> $digests 32 字节二进制摘要
     * @return array<string, array<string, mixed>> 键为摘要 hex，值为原始行
     */
    public function findRows(array $digests): array
    {
        if ($digests === []) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($digests as $index => $digest) {
            $placeholders[] = ':key' . $index;
            $params['key' . $index] = $digest;
        }
        $sql = 'SELECT id, cache_key, payload, expire_time FROM sand_system_cache'
            . ' WHERE cache_key IN (' . implode(',', $placeholders) . ')'
            . ' AND expire_time > ' . $this->dialect->nowExpression();
        if ($this->dialect === LockDialect::Mysql) {
            $sql = preg_replace('/^SELECT /', 'SELECT /*+ MAX_EXECUTION_TIME(200) */ ', $sql, 1) ?? $sql;
        }
        $types = [];
        foreach (array_keys($params) as $name) {
            $types[$name] = ParameterType::BINARY;
        }
        if ($this->dialect === LockDialect::Postgres) {
            // 语句级预算走 SET LOCAL，必须在事务内；只读点查开短事务取出即提交
            $this->conn->beginTransaction();
            try {
                $this->conn->executeStatement('SET LOCAL statement_timeout = 200');
                $rows = $this->conn->executeQuery($sql, $params, $types)->fetchAllAssociative();
                $this->conn->commit();
            } catch (\Throwable $error) {
                try {
                    if ($this->conn->isTransactionActive()) {
                        $this->conn->rollBack();
                    }
                } catch (\Throwable) {
                    // 回滚失败按查询失败处理
                }
                throw $error;
            }
        } else {
            $rows = $this->conn->executeQuery($sql, $params, $types)->fetchAllAssociative();
        }
        $out = [];
        foreach ($rows as $row) {
            $digestBin = $row['cache_key'];
            if (is_resource($digestBin)) {
                $digestBin = stream_get_contents($digestBin);
            }
            if (is_string($digestBin)) {
                $out[bin2hex($digestBin)] = $row;
            }
        }

        return $out;
    }

    /**
     * 预热写入：受保护事务内调用（fencing 由 DatabaseLeaseLock::guard 负责）。
     * 新键消费调用方传入的雪花 id；同键刷新保留原 id，只换载荷与到期。
     *
     * @param list<array{id: int, digest: string, payload: string|null, ttl_seconds: int}> $rows
     *        digest 为 32 字节二进制；payload null 表示空值占位
     */
    public function storeRows(array $rows): void
    {
        foreach ($rows as $row) {
            $existing = $this->conn->executeQuery(
                'SELECT id FROM sand_system_cache WHERE cache_key = :cache_key',
                ['cache_key' => $row['digest']],
                ['cache_key' => ParameterType::BINARY],
            )->fetchOne();
            $expireSeconds = max(1, $row['ttl_seconds']);
            if ($existing !== false && $existing !== null) {
                $this->conn->executeStatement(
                    'UPDATE sand_system_cache SET payload = :payload,'
                    . ' expire_time = ' . $this->expireExpression($expireSeconds) . ','
                    . ' update_time = ' . $this->dialect->nowExpression()
                    . ' WHERE cache_key = :cache_key',
                    ['payload' => $row['payload'], 'cache_key' => $row['digest']],
                    ['payload' => ParameterType::BINARY, 'cache_key' => ParameterType::BINARY],
                );
            } else {
                $this->conn->executeStatement(
                    'INSERT INTO sand_system_cache (id, cache_key, payload, expire_time, create_time, update_time)'
                    . ' VALUES (:id, :cache_key, :payload, ' . $this->expireExpression($expireSeconds) . ','
                    . ' ' . $this->dialect->nowExpression() . ', ' . $this->dialect->nowExpression() . ')',
                    ['id' => $row['id'], 'cache_key' => $row['digest'], 'payload' => $row['payload']],
                    ['cache_key' => ParameterType::BINARY, 'payload' => ParameterType::BINARY],
                );
            }
        }
    }

    /**
     * 删除指定摘要行：只供预热激活哨兵的失败清理与同版本重跑前撤场使用。
     * 调用方必须处在受保护事务内并完成 fencing；本方法不承接普通缓存键淘汰。
     *
     * @param list<string> $digests 32 字节二进制摘要
     */
    public function deleteRows(array $digests): int
    {
        if ($digests === []) {
            return 0;
        }
        $placeholders = [];
        $params = [];
        $types = [];
        foreach ($digests as $index => $digest) {
            if (strlen($digest) !== 32) {
                throw new \InvalidArgumentException('缓存摘要必须恰 32 字节');
            }
            $placeholders[] = ':key' . $index;
            $params['key' . $index] = $digest;
            $types['key' . $index] = ParameterType::BINARY;
        }

        return (int) $this->conn->executeStatement(
            'DELETE FROM sand_system_cache WHERE cache_key IN (' . implode(',', $placeholders) . ')',
            $params,
            $types,
        );
    }

    /**
     * TTL 清理单批：候选批 200 行按 (expire_time,id) 排序锁定后硬删。
     * 返回删除行数；零行即本轮结束。调用方负责事务与 fencing。
     */
    public function deleteExpiredBatch(int $batchSize = 200): int
    {
        if ($batchSize < 1 || $batchSize > 200) {
            throw new \InvalidArgumentException('清理批量必须在 1-200 之间');
        }
        // 每批取新 cutoff 且只用数据库时间：应用时钟回拨不得影响到期判定
        $now = $this->conn->executeQuery($this->dialect->nowSql())->fetchOne();
        if (!is_string($now)) {
            throw new \RuntimeException('数据库时间读取失败');
        }
        $cutoff = $this->dialect === LockDialect::Mysql
            ? (\DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $now, new \DateTimeZone('UTC'))
                ?: new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v')
            : $now;

        return (int) $this->conn->executeStatement(
            $this->dialect->cacheDeleteExpiredSql($batchSize),
            ['cutoff' => $cutoff],
        );
    }

    /**
     * 容量核对：预热前验证总行数与字节数不超部署上限（含两代共存）。
     *
     * @return array{rows: int, bytes: int}
     */
    public function measureUsage(): array
    {
        $lengthExpr = match ($this->dialect) {
            LockDialect::Postgres => 'octet_length(payload)',
            LockDialect::Mysql => 'OCTET_LENGTH(payload)',
        };
        $row = $this->conn->executeQuery(
            'SELECT COUNT(*) AS rows_total, COALESCE(SUM(' . $lengthExpr . '), 0) AS bytes_total FROM sand_system_cache',
        )->fetchAssociative();

        if (!is_array($row)) {
            return ['rows' => 0, 'bytes' => 0];
        }
        $rowsTotal = $row['rows_total'];
        $bytesTotal = $row['bytes_total'];
        $rowsCount = is_int($rowsTotal) || (is_string($rowsTotal) && ctype_digit($rowsTotal)) ? (int) $rowsTotal : 0;
        $bytesCount = is_int($bytesTotal) || (is_string($bytesTotal) && ctype_digit($bytesTotal)) ? (int) $bytesTotal : 0;

        return ['rows' => $rowsCount, 'bytes' => $bytesCount];
    }

    private function expireExpression(int $ttlSeconds): string
    {
        return match ($this->dialect) {
            LockDialect::Postgres => 'clock_timestamp() + make_interval(secs => ' . $ttlSeconds . ')',
            LockDialect::Mysql => 'UTC_TIMESTAMP(3) + INTERVAL ' . $ttlSeconds . ' SECOND',
        };
    }
}
