<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 逻辑备份：按显式列清单逐行流式写出 gzip JSONL，字符串统一 base64，
 * 不在内存里拼整库数组。恢复前先比对表与列形状，不一致就拒绝继续。
 */
final class LogicalBackup
{
    private const FORMAT = 1;
    private const STRING_MARK = '__sand_string';

    /**
     * @return array{tables: int, rows: int, sha256: string}
     */
    public static function snapshot(Connection $connection, string $file): array
    {
        $parent = dirname($file);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new SetupException('无法创建备份目录：' . $parent);
        }
        $handle = gzopen($file, 'wb9');
        if ($handle === false) {
            throw new SetupException('无法写入备份文件：' . $file);
        }
        $dialect = SqlDialect::fromConnection($connection);
        $tables = [];
        $rows = 0;
        $closed = false;
        $connection->beginTransaction();
        try {
            if ($dialect->isPostgresql()) {
                // PG 默认 READ COMMITTED 每句话一个快照；备份必须先升到 REPEATABLE READ。
                // MySQL InnoDB 默认 REPEATABLE READ，首个一致性读即建立全事务快照。
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $tables = self::listTables($connection, $dialect);
            self::writeLine($handle, [
                'type' => 'meta',
                'format' => self::FORMAT,
                'created_time' => gmdate('Y-m-d\TH:i:s\Z'),
                'driver' => $dialect->isMysql() ? 'mysql' : 'postgres',
                'database' => (string) ($connection->getParams()['dbname'] ?? ''),
            ]);
            foreach ($tables as $table) {
                $columns = self::listColumns($connection, $dialect, $table);
                self::writeLine($handle, [
                    'type' => 'table',
                    'name' => $table,
                    'columns' => array_keys($columns),
                    'column_types' => $columns,
                ]);
                $quotedColumns = [];
                foreach (array_keys($columns) as $column) {
                    $quotedColumns[] = $dialect->identifier($column);
                }
                $sql = 'SELECT ' . implode(', ', $quotedColumns) . ' FROM ' . $dialect->identifier($table);
                foreach ($connection->executeQuery($sql)->iterateAssociative() as $row) {
                    $values = [];
                    foreach (array_keys($columns) as $column) {
                        $values[] = self::encodeValue($row[$column] ?? null);
                    }
                    self::writeLine($handle, [
                        'type' => 'row',
                        'table' => $table,
                        'values' => $values,
                    ]);
                    $rows++;
                }
            }
            self::writeLine($handle, [
                'type' => 'end',
                'tables' => count($tables),
                'rows' => $rows,
            ]);
            if (!gzclose($handle)) {
                throw new SetupException('备份文件收尾失败：' . $file);
            }
            $closed = true;
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if (!$closed) {
                gzclose($handle);
            }
            @unlink($file);
            throw $error;
        }
        chmod($file, 0600);
        $hash = hash_file('sha256', $file);
        if (!is_string($hash)) {
            throw new SetupException('备份文件校验和计算失败：' . $file);
        }

        return ['tables' => count($tables), 'rows' => $rows, 'sha256' => $hash];
    }

    /**
     * 校验 gzip 可读、格式完整、结束行计数吻合，并返回文件 sha256。
     *
     * @return array{sha256: string, tables: int, rows: int, driver: string, database: string}
     */
    public static function verify(string $file): array
    {
        $layout = self::readLayout($file);
        $hash = hash_file('sha256', $file);
        if (!is_string($hash)) {
            throw new SetupException('备份文件校验和计算失败：' . $file);
        }

        return [
            'sha256' => $hash,
            'tables' => $layout['table_count'],
            'rows' => $layout['row_count'],
            'driver' => $layout['driver'],
            'database' => $layout['database'],
        ];
    }

    /**
     * 生产回滚只恢复数据、不执行 down 迁移。升级应遵守 expand/contract：
     * 当前库可以多出扩展开的表或列，但备份里的每张表、每一列必须仍在。
     */
    public static function assertSchemaCanRestore(Connection $connection, string $file): void
    {
        $dialect = SqlDialect::fromConnection($connection);
        $expected = self::readLayout($file)['tables'];
        $currentTables = self::listTables($connection, $dialect);
        foreach ($expected as $table => $columns) {
            if (!in_array($table, $currentTables, true)) {
                throw new SetupException('当前库缺少备份表 ' . $table . '，结构已发生不可逆收缩，拒绝自动回滚');
            }
            $currentColumns = array_keys(self::listColumns($connection, $dialect, $table));
            foreach (array_keys($columns) as $column) {
                if (!in_array($column, $currentColumns, true)) {
                    throw new SetupException('当前库缺少备份列 ' . $table . '.' . $column . '，结构已发生不可逆收缩，拒绝自动回滚');
                }
            }
        }
    }

    /**
     * 将业务数据恢复到备份时点。只恢复备份登记过的 sand_* 业务表；
     * 迁移账本与 expand 新增表保持不动，由旧制品自然忽略新增结构。
     */
    public static function restore(Connection $connection, string $file): void
    {
        self::assertSchemaCanRestore($connection, $file);
        $dialect = SqlDialect::fromConnection($connection);
        $layout = self::readLayout($file);
        if ($dialect->isPostgresql()) {
            self::restorePostgresql($connection, $dialect, $layout, $file);
            return;
        }
        self::restoreMysql($connection, $dialect, $layout, $file);
    }

    /**
     * PG 的外键环（user.dept_id ↔ dept.leader_id）无法靠固定表序解开；
     * 在单事务内先删除外键、回填后按pg_get_constraintdef原文重建。PG DDL
     * 可随事务回滚，表 owner 即可执行，不需要 superuser 关闭系统触发器。
     *
     * @param array{tables: array<string, array<string, string>>, table_count: int, row_count: int, driver: string, database: string} $layout
     */
    private static function restorePostgresql(
        Connection $connection,
        SqlDialect $dialect,
        array $layout,
        string $file,
    ): void {
        $tables = self::restoreTables($connection, $dialect);
        $connection->beginTransaction();
        try {
            if ($tables !== []) {
                $foreignKeys = self::postgresqlForeignKeys($connection, $tables);
                foreach ($foreignKeys as $foreignKey) {
                    $connection->executeStatement(
                        'ALTER TABLE ' . $dialect->identifier($foreignKey['table'])
                        . ' DROP CONSTRAINT ' . $dialect->identifier($foreignKey['name']),
                    );
                }
                $quoted = [];
                foreach ($tables as $table) {
                    $quoted[] = $dialect->identifier($table);
                }
                $connection->executeStatement('TRUNCATE TABLE ' . implode(', ', $quoted) . ' RESTART IDENTITY CASCADE');
                self::insertRows($connection, $dialect, $layout, $file);
                self::resetPostgresqlSequences($connection, $dialect, $layout);
                foreach ($foreignKeys as $foreignKey) {
                    $connection->executeStatement(
                        'ALTER TABLE ' . $dialect->identifier($foreignKey['table'])
                        . ' ADD CONSTRAINT ' . $dialect->identifier($foreignKey['name'])
                        . ' ' . $foreignKey['definition'],
                    );
                }
            } else {
                self::insertRows($connection, $dialect, $layout, $file);
            }
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw new SetupException('恢复备份失败，数据库仍保持恢复前状态：' . $error->getMessage(), 0, $error);
        }
    }


    /**
     * 显式回填 identity 主键不会推进 PG 序列；恢复到备份时点后必须把序列
     * 对齐全表最大值，否则旧制品下一张工单/用户可能撞主键。
     *
     * @param array{tables: array<string, array<string, string>>, table_count: int, row_count: int, driver: string, database: string} $layout
     */
    private static function resetPostgresqlSequences(Connection $connection, SqlDialect $dialect, array $layout): void
    {
        foreach (self::dataTables($layout) as $table) {
            $columns = $layout['tables'][$table];
            if (!array_key_exists('id', $columns)) {
                continue;
            }
            $sequence = $connection->fetchOne(
                'SELECT pg_get_serial_sequence(:table_name, :column_name)',
                ['table_name' => $table, 'column_name' => 'id'],
            );
            if (!is_string($sequence) || $sequence === '') {
                continue;
            }
            $max = $connection->fetchOne('SELECT MAX(id) FROM ' . $dialect->identifier($table));
            if ($max === null || $max === false) {
                $connection->executeStatement('SELECT setval(CAST(? AS regclass), 1, false)', [$sequence]);
                continue;
            }
            if (!is_int($max) && !(is_string($max) && ctype_digit($max))) {
                throw new SetupException('PostgreSQL identity 最大值读取失败：' . $table);
            }
            $connection->executeStatement('SELECT setval(CAST(? AS regclass), ?, true)', [$sequence, (int) $max]);
        }
    }

    /**
     * @param list<string> $tables
     * @return list<array{table: string, name: string, definition: string}>
     */
    private static function postgresqlForeignKeys(Connection $connection, array $tables): array
    {
        if ($tables === []) {
            return [];
        }
        $rows = $connection->fetchAllAssociative(
            "SELECT cls.relname AS table_name, con.conname AS constraint_name, pg_get_constraintdef(con.oid) AS definition"
            . " FROM pg_constraint con"
            . " JOIN pg_class cls ON cls.oid = con.conrelid"
            . " JOIN pg_namespace ns ON ns.oid = cls.relnamespace"
            . " WHERE con.contype = 'f' AND ns.nspname = 'public'"
            . " ORDER BY cls.relname, con.conname",
        );
        $wanted = array_fill_keys($tables, true);
        $keys = [];
        foreach ($rows as $row) {
            $table = $row['table_name'] ?? null;
            $name = $row['constraint_name'] ?? null;
            $definition = $row['definition'] ?? null;
            if (!is_string($table) || !isset($wanted[$table])) {
                continue;
            }
            if (!is_string($name) || preg_match('/^[a-z0-9_]+$/', $name) !== 1 || !is_string($definition) || $definition === '') {
                throw new SetupException('PostgreSQL 外键元数据读取失败：' . $table);
            }
            $keys[] = ['table' => $table, 'name' => $name, 'definition' => $definition];
        }

        return $keys;
    }

    /**
     * MySQL 用 DELETE 放在单事务里，不用会隐式提交的 TRUNCATE；失败时整批回滚，
     * FOREIGN_KEY_CHECKS 只影响当前连接，finally 恢复后不会穿透连接池。
     *
     * @param array{tables: array<string, array<string, string>>, table_count: int, row_count: int, driver: string, database: string} $layout
     */
    private static function restoreMysql(
        Connection $connection,
        SqlDialect $dialect,
        array $layout,
        string $file,
    ): void {
        try {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
            $connection->beginTransaction();
            try {
                foreach (self::restoreTables($connection, $dialect) as $table) {
                    $connection->executeStatement('DELETE FROM ' . $dialect->identifier($table));
                }
                self::insertRows($connection, $dialect, $layout, $file);
                $connection->commit();
            } catch (\Throwable $error) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                throw $error;
            }
        } catch (\Throwable $error) {
            throw new SetupException(
                'MySQL 恢复备份失败，数据库已回滚到恢复前状态：' . $error->getMessage(),
                0,
                $error,
            );
        } finally {
            try {
                $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
            } catch (\Throwable) {
                // 原始恢复错误优先；连接断开时 FOREIGN_KEY_CHECKS 随会话消失
            }
        }
    }


    /** @return list<string> */
    private static function restoreTables(Connection $connection, SqlDialect $dialect): array
    {
        return array_values(array_filter(
            self::listTables($connection, $dialect),
            static fn (string $table): bool => $table !== 'sand_system_schema_migration',
        ));
    }

    /**
     * 迁移账本不是业务数据：数据回滚不清空它。expand 迁移已留下的结构仍被视为
     * 已应用，避免旧制品回退后再升级时重复 CREATE 同一批表或列。
     *
     * @param array{tables: array<string, array<string, string>>, table_count: int, row_count: int, driver: string, database: string} $layout
     * @return list<string>
     */
    private static function dataTables(array $layout): array
    {
        return array_values(array_filter(
            array_keys($layout['tables']),
            static fn (string $table): bool => $table !== 'sand_system_schema_migration',
        ));
    }

    /**
     * @param array{tables: array<string, array<string, string>>, table_count: int, row_count: int, driver: string, database: string} $layout
     */
    private static function insertRows(Connection $connection, SqlDialect $dialect, array $layout, string $file): void
    {
        $handle = self::openBackup($file);
        try {
            while (($line = gzgets($handle)) !== false) {
                $item = json_decode($line, true);
                if (!is_array($item) || ($item['type'] ?? '') !== 'row') {
                    continue;
                }
                $table = self::readString($item, 'table');
                if ($table === 'sand_system_schema_migration') {
                    continue;
                }
                $columns = $layout['tables'][$table] ?? null;
                if ($columns === null || !isset($item['values']) || !is_array($item['values'])) {
                    throw new SetupException('备份行格式非法');
                }
                $names = array_keys($columns);
                if (count($item['values']) !== count($names)) {
                    throw new SetupException('备份行列数与表结构不一致：' . $table);
                }
                $values = [];
                $types = [];
                foreach ($names as $index => $column) {
                    $values[$column] = self::decodeValue($item['values'][$index] ?? null);
                    $types[$column] = self::parameterType($columns[$column], $dialect);
                }
                $connection->insert($table, $values, $types);
            }
        } finally {
            gzclose($handle);
        }
    }

    /** @return array<string, string> 列名 => information_schema data_type */
    private static function listColumns(Connection $connection, SqlDialect $dialect, string $table): array
    {
        if ($dialect->isMysql()) {
            $rows = $connection->fetchAllAssociative(
                'SELECT column_name, data_type FROM information_schema.columns'
                . ' WHERE table_schema = DATABASE() AND table_name = :table ORDER BY ordinal_position',
                ['table' => $table],
            );
        } else {
            $rows = $connection->fetchAllAssociative(
                'SELECT column_name, data_type FROM information_schema.columns'
                . ' WHERE table_schema = :schema AND table_name = :table ORDER BY ordinal_position',
                ['schema' => 'public', 'table' => $table],
            );
        }
        $columns = [];
        foreach ($rows as $row) {
            $name = $row['column_name'] ?? $row['COLUMN_NAME'] ?? null;
            $type = $row['data_type'] ?? $row['DATA_TYPE'] ?? null;
            if (is_string($name) && preg_match('/^[a-z0-9_]+$/', $name) === 1 && is_string($type)) {
                $columns[$name] = strtolower($type);
            }
        }
        if ($columns === []) {
            throw new SetupException('读取不到表列清单：' . $table);
        }

        return $columns;
    }

    /** @return list<string> */
    private static function listTables(Connection $connection, SqlDialect $dialect): array
    {
        if ($dialect->isMysql()) {
            $values = $connection->fetchFirstColumn(
                "SELECT table_name FROM information_schema.tables"
                . " WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
                . " AND table_name LIKE 'sand\\_%' ORDER BY table_name",
            );
        } else {
            $values = $connection->fetchFirstColumn(
                "SELECT table_name FROM information_schema.tables"
                . " WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"
                . " AND table_name LIKE 'sand\\_%' ORDER BY table_name",
            );
        }
        $tables = [];
        foreach ($values as $value) {
            if (is_string($value) && preg_match('/^sand_[a-z0-9_]+$/', $value) === 1) {
                $tables[] = $value;
            }
        }

        return $tables;
    }

    /**
     * @return array{tables: array<string, array<string, string>>, table_count: int, row_count: int, driver: string, database: string}
     */
    private static function readLayout(string $file): array
    {
        $handle = self::openBackup($file);
        $tables = [];
        $driver = '';
        $database = '';
        $format = 0;
        $tableCount = 0;
        $rowCount = 0;
        $rowsSeen = 0;
        $finished = false;
        try {
            while (($line = gzgets($handle)) !== false) {
                $item = json_decode($line, true);
                if (!is_array($item)) {
                    throw new SetupException('备份文件不是合法 JSONL');
                }
                $type = $item['type'] ?? '';
                if ($type === 'meta') {
                    $format = is_int($item['format'] ?? null) ? $item['format'] : 0;
                    $driver = self::readString($item, 'driver');
                    $database = self::readString($item, 'database');
                    continue;
                }
                if ($type === 'table') {
                    $name = self::readString($item, 'name');
                    $names = $item['columns'] ?? null;
                    $types = $item['column_types'] ?? null;
                    if (!is_array($names) || !is_array($types)) {
                        throw new SetupException('备份表结构行格式非法');
                    }
                    $columns = [];
                    foreach ($names as $column) {
                        if (!is_string($column) || !isset($types[$column]) || !is_string($types[$column])) {
                            throw new SetupException('备份表列结构格式非法');
                        }
                        $columns[$column] = $types[$column];
                    }
                    $tables[$name] = $columns;
                    $tableCount++;
                    continue;
                }
                if ($type === 'row') {
                    $rowsSeen++;
                    continue;
                }
                if ($type === 'end') {
                    $finished = true;
                    $rowCount = is_int($item['rows'] ?? null) ? $item['rows'] : -1;
                    $expectedTables = is_int($item['tables'] ?? null) ? $item['tables'] : -1;
                    if ($rowCount !== $rowsSeen || $expectedTables !== $tableCount) {
                        throw new SetupException('备份结束行计数不吻合');
                    }
                }
            }
        } finally {
            gzclose($handle);
        }
        if (!$finished || $format !== self::FORMAT) {
            throw new SetupException('备份文件缺少有效的 meta/end 行');
        }

        return [
            'tables' => $tables,
            'table_count' => $tableCount,
            'row_count' => $rowCount,
            'driver' => $driver,
            'database' => $database,
        ];
    }

    /** @return resource */
    private static function openBackup(string $file)
    {
        $handle = gzopen($file, 'rb');
        if ($handle === false) {
            throw new SetupException('备份文件不可读：' . $file);
        }

        return $handle;
    }

    /** @param array<mixed> $item */
    private static function readString(array $item, string $key): string
    {
        $value = $item[$key] ?? null;
        if (!is_string($value)) {
            throw new SetupException('备份文件字段缺失：' . $key);
        }

        return $value;
    }

    /**
     * @param resource $handle
     * @param array<string, mixed> $item
     */
    private static function writeLine($handle, array $item): void
    {
        $json = json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || gzwrite($handle, $json . "\n") === false) {
            throw new SetupException('备份文件写入失败');
        }
    }

    private static function encodeValue(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_string($value)) {
            return [self::STRING_MARK => base64_encode($value)];
        }

        throw new SetupException('备份遇到不支持的字段类型：' . get_debug_type($value));
    }

    private static function decodeValue(mixed $value): mixed
    {
        if (is_array($value) && count($value) === 1 && isset($value[self::STRING_MARK]) && is_string($value[self::STRING_MARK])) {
            $decoded = base64_decode($value[self::STRING_MARK], true);
            if ($decoded === false) {
                throw new SetupException('备份字符串解码失败');
            }

            return $decoded;
        }
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        throw new SetupException('备份字段类型非法：' . get_debug_type($value));
    }

    private static function parameterType(string $columnType, SqlDialect $dialect): ParameterType
    {
        if ($dialect->isPostgresql() && $columnType === 'boolean') {
            return ParameterType::BOOLEAN;
        }
        if (in_array($columnType, ['bigint', 'integer', 'smallint', 'int', 'tinyint'], true)) {
            return ParameterType::INTEGER;
        }
        if (in_array($columnType, ['bytea', 'binary', 'varbinary', 'blob'], true)) {
            return ParameterType::BINARY;
        }

        return ParameterType::STRING;
    }
}
