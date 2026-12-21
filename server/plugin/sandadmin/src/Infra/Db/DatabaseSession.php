<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDO;

final class DatabaseSession
{
    public const PURPOSE_RUNTIME = 'runtime';
    public const PURPOSE_MIGRATION = 'migration';
    public const PURPOSE_REPLICA = 'replica';

    private const MYSQL_SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /** @return list<string> */
    public static function purposes(): array
    {
        return [self::PURPOSE_RUNTIME, self::PURPOSE_MIGRATION, self::PURPOSE_REPLICA];
    }

    public static function initialize(PDO $pdo, string $purpose = self::PURPOSE_RUNTIME): void
    {
        if (!in_array($purpose, self::purposes(), true)) {
            throw new \InvalidArgumentException('数据库会话用途非法');
        }
        $dialect = SqlDialect::fromPdo($pdo);
        foreach ($dialect->sessionStatements($purpose) as $statement) {
            DatabaseControl::exec($pdo, $statement);
        }
        self::assertInitialized($pdo, $dialect, $purpose);
    }

    private static function assertInitialized(PDO $pdo, SqlDialect $dialect, string $purpose): void
    {
        if ($dialect->isPostgresql()) {
            $statementTimeout = $purpose === self::PURPOSE_MIGRATION ? '300 seconds' : '5 seconds';
            $select = "SELECT current_setting('client_encoding') AS client_encoding, "
                . "current_setting('TimeZone') AS time_zone, "
                . "current_setting('transaction_isolation') AS transaction_isolation, "
                . "current_setting('statement_timeout')::interval = interval '" . $statementTimeout . "' AS statement_timeout_ok, "
                . "current_setting('lock_timeout')::interval = interval '5 seconds' AS lock_timeout_ok";
            if ($purpose !== self::PURPOSE_MIGRATION) {
                $select .= ", current_setting('idle_in_transaction_session_timeout')::interval = interval '10 seconds' AS idle_timeout_ok";
            }
            $statement = DatabaseControl::query($pdo, $select);
            $row = $statement instanceof \PDOStatement ? $statement->fetch(PDO::FETCH_ASSOC) : false;
            $idleOk = $purpose === self::PURPOSE_MIGRATION
                || (is_array($row) && in_array($row['idle_timeout_ok'] ?? false, [true, 't', '1', 1], true));
            if (!is_array($row)
                || strtoupper(self::rowString($row, 'client_encoding')) !== 'UTF8'
                || !in_array(self::rowString($row, 'time_zone'), ['UTC', 'Etc/UTC'], true)
                || strtolower(self::rowString($row, 'transaction_isolation')) !== 'read committed'
                || !in_array($row['statement_timeout_ok'], [true, 't', '1', 1], true)
                || !in_array($row['lock_timeout_ok'], [true, 't', '1', 1], true)
                || !$idleOk
            ) {
                throw new \RuntimeException('数据库会话初始化验证失败');
            }

            return;
        }

        $statement = DatabaseControl::query(
            $pdo,
            'SELECT @@session.time_zone AS time_zone, @@session.sql_mode AS sql_mode, '
            . '@@session.transaction_isolation AS transaction_isolation, @@session.max_execution_time AS max_execution_time, '
            . '@@session.innodb_lock_wait_timeout AS innodb_lock_wait_timeout, @@session.lock_wait_timeout AS lock_wait_timeout, '
            . '@@session.character_set_connection AS character_set_connection'
        );
        $row = $statement instanceof \PDOStatement ? $statement->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($row)
            || self::rowString($row, 'time_zone') !== '+00:00'
            || strtoupper(self::rowString($row, 'sql_mode')) !== self::MYSQL_SQL_MODE
            || strtoupper(self::rowString($row, 'transaction_isolation')) !== 'READ-COMMITTED'
            || self::rowInt($row, 'max_execution_time') !== 5000
            || self::rowInt($row, 'innodb_lock_wait_timeout') !== 5
            || self::rowInt($row, 'lock_wait_timeout') !== 5
            || strtolower(self::rowString($row, 'character_set_connection')) !== 'utf8mb4'
        ) {
            throw new \RuntimeException('数据库会话初始化验证失败');
        }
    }

    /** @param array<array-key, mixed> $row */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }

        return '';
    }

    /** @param array<array-key, mixed> $row */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int)$value;
        }

        return -1;
    }

}
