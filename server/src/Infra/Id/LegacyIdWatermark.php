<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 启动期实读存量编号水位。尚未切换的受控表必须和排干证明逐表一致；
 * 已越过 floor 的表承担重启复核，task_run 按延期语义单独校验。
 */
final class LegacyIdWatermark
{
    /** @return array<string, array{max_id:string,next_value:string,sequence_stable:bool}> */
    public static function readPdo(\PDO $pdo): array
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'pgsql' && $driver !== 'mysql') {
            throw new SnowflakeConfigException('存量编号水位只支持 PostgreSQL 或 MySQL');
        }
        $statsExpiry = null;
        if ($driver === 'mysql') {
            // information_schema.TABLES 的 AUTO_INCREMENT 有统计缓存；只把本次探测会话切成实时读，结束后恢复原值。
            $current = $pdo->query('SELECT @@SESSION.information_schema_stats_expiry');
            $value = $current instanceof \PDOStatement ? $current->fetchColumn() : false;
            if (!is_numeric($value)) {
                throw new SnowflakeConfigException('无法读取 MySQL 元数据缓存策略');
            }
            $statsExpiry = (int) $value;
            if ($pdo->exec('SET SESSION information_schema_stats_expiry = 0') === false) {
                throw new SnowflakeConfigException('无法关闭 MySQL 元数据缓存');
            }
        }
        try {
            $result = [];
            foreach (LegacyIdPolicy::listWatermarkTables() as $table) {
                $result[$table] = [
                    'max_id' => self::readMaxId($pdo, $table),
                    'next_value' => $driver === 'mysql' ? self::readMysqlNextValue($pdo, $table) : self::readPostgresNextValue($pdo, $table),
                    // PostgreSQL identity 序列不会被显式雪花推进；MySQL auto_increment 会被显式大 id 推进。
                    'sequence_stable' => $driver === 'pgsql',
                ];
            }
        } finally {
            if ($statsExpiry !== null) {
                if ($pdo->exec('SET SESSION information_schema_stats_expiry = ' . $statsExpiry) === false) {
                    throw new SnowflakeConfigException('无法恢复 MySQL 元数据缓存策略');
                }
            }
        }

        return $result;
    }

    private static function readMaxId(\PDO $pdo, string $table): string
    {
        $statement = $pdo->query('SELECT MAX(id) FROM ' . $table);
        if (!$statement instanceof \PDOStatement) {
            throw new SnowflakeConfigException('无法读取 ' . $table . ' 存量编号上界');
        }
        $value = $statement->fetchColumn();
        if ($value === null || $value === false) {
            return '0';
        }

        return self::parseDecimal($value, $table . '.max_id', true);
    }

    private static function readMysqlNextValue(\PDO $pdo, string $table): string
    {
        $statement = $pdo->prepare('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
        if (!$statement instanceof \PDOStatement) {
            throw new SnowflakeConfigException('无法读取 MySQL 自增水位');
        }
        $statement->execute(['table' => $table]);
        $value = $statement->fetchColumn();
        if ($value === null || $value === false) {
            throw new SnowflakeConfigException('MySQL 缺少 ' . $table . ' 自增水位');
        }

        return self::parseDecimal($value, $table . '.next_value', false);
    }

    private static function readPostgresNextValue(\PDO $pdo, string $table): string
    {
        $statement = $pdo->prepare("SELECT pg_get_serial_sequence(:table_name, 'id') AS sequence_name");
        if (!$statement instanceof \PDOStatement) {
            throw new SnowflakeConfigException('无法定位 PostgreSQL identity 序列');
        }
        $statement->execute(['table_name' => $table]);
        $sequence = $statement->fetchColumn();
        if (!is_string($sequence) || preg_match('/^[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?$/', $sequence) !== 1) {
            throw new SnowflakeConfigException('PostgreSQL ' . $table . ' identity 序列缺失或名称非法');
        }
        $quoted = [];
        foreach (explode('.', $sequence) as $part) {
            $quoted[] = '"' . $part . '"';
        }
        $sequenceStatement = $pdo->query('SELECT last_value, is_called FROM ' . implode('.', $quoted));
        $row = $sequenceStatement instanceof \PDOStatement ? $sequenceStatement->fetch(\PDO::FETCH_ASSOC) : false;
        if (!is_array($row)) {
            throw new SnowflakeConfigException('无法读取 PostgreSQL ' . $table . ' 序列水位');
        }
        $last = self::parseDecimal($row['last_value'] ?? null, $table . '.next_value', false);
        $called = $row['is_called'] ?? null;
        $isCalled = $called === true || $called === 't' || $called === '1' || $called === 1;

        return $isCalled ? self::incrementDecimal($last) : $last;
    }

    private static function parseDecimal(mixed $value, string $field, bool $allowZero): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || preg_match($allowZero ? '/^(0|[1-9][0-9]*)$/' : '/^[1-9][0-9]*$/', $value) !== 1 || strlen($value) > 18) {
            throw new SnowflakeConfigException('启动实测水位 ' . $field . ' 不是 bigint 安全范围内的十进制');
        }

        return $value;
    }

    private static function incrementDecimal(string $value): string
    {
        if (strlen($value) > 18) {
            throw new SnowflakeConfigException('启动实测序列水位超出 bigint 安全范围');
        }

        return (string) ((int) $value + 1);
    }
}
