<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 插件迁移 SQL 许可范围校验器（P0-08）：
 * 1. 只允许受控的声明式 DDL（建表、改表、建/删索引、删表、表/列/索引注释）；
 * 2. 禁止事务控制、会话/库/schema 切换、角色/授权变更、动态 SQL、存储过程/触发器/函数/扩展与 DML；
 * 3. 解析所有目标对象与引用对象，禁止跨 schema、禁止触及 sand_system_* 宿主对象，
 *    目标表必须属于本插件所有权前缀；无法可靠解析的 SQL 一律拒绝。
 */
final class PluginMigrationSqlValidator
{
    /**
     * 校验整份插件迁移 SQL；不合规直接抛 MigrationException。
     */
    public static function assertAllowed(string $sql, MigrationOwnershipScope $scope, MigrationDialect $dialect): void
    {
        if ($scope->isHost()) {
            return;
        }
        $statements = SqlStatementSplitter::split($sql);
        if ($statements === []) {
            throw new MigrationException("插件 {$scope->namespace} 迁移文件不包含有效 SQL 语句");
        }
        foreach ($statements as $statement) {
            self::assertStatementAllowed($statement, $scope, $dialect);
        }
    }

    public static function assertStatementAllowed(
        string $statement,
        MigrationOwnershipScope $scope,
        MigrationDialect $dialect,
    ): void {
        if ($scope->isHost()) {
            return;
        }
        $cleaned = self::stripLeadingComments($statement);
        $singleLine = preg_replace('/\s+/', ' ', trim($cleaned)) ?? trim($cleaned);
        if ($singleLine === '') {
            throw new MigrationException("插件 {$scope->namespace} 迁移包含空语句");
        }
        $upper = strtoupper($singleLine);

        self::assertNoForbiddenConstructs($upper, $scope->namespace, $dialect);

        if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+([^\s(]+)/i', $singleLine, $match) === 1) {
            $table = self::extractOwnedTableName($match[1], $scope, 'CREATE TABLE');
            self::assertReferencesAllowed($singleLine, $scope, $table);

            return;
        }

        if (preg_match('/^ALTER\s+TABLE\s+(?:ONLY\s+)?([^\s]+)/i', $singleLine, $match) === 1) {
            $table = self::extractOwnedTableName($match[1], $scope, 'ALTER TABLE');
            self::assertReferencesAllowed($singleLine, $scope, $table);

            return;
        }

        if (preg_match('/^DROP\s+TABLE\s+([^\s;]+)/i', $singleLine, $match) === 1) {
            self::extractOwnedTableName($match[1], $scope, 'DROP TABLE');

            return;
        }

        if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+([^\s]+)\s+ON\s+(?:ONLY\s+)?([^\s(]+)/i', $singleLine, $match) === 1) {
            self::assertIndexNameAllowed($match[1], $scope);
            self::extractOwnedTableName($match[2], $scope, 'CREATE INDEX');

            return;
        }

        if (preg_match('/^DROP\s+INDEX\s+([^\s;]+)(?:\s+ON\s+([^\s;]+))?/i', $singleLine, $match) === 1) {
            self::assertIndexNameAllowed($match[1], $scope);
            if (isset($match[2])) {
                self::extractOwnedTableName($match[2], $scope, 'DROP INDEX');
            }

            return;
        }

        if ($dialect === MigrationDialect::Postgres
            && preg_match('/^COMMENT\s+ON\s+(TABLE|COLUMN|INDEX)\s+([^\s]+)\s+IS\b/i', $singleLine, $match) === 1) {
            $kind = strtoupper($match[1]);
            $target = $match[2];
            if ($kind === 'TABLE') {
                self::extractOwnedTableName($target, $scope, 'COMMENT ON TABLE');
            } elseif ($kind === 'COLUMN') {
                $parts = explode('.', $target);
                if (count($parts) !== 2) {
                    throw new MigrationException(
                        "插件 {$scope->namespace} 的 COMMENT ON COLUMN 禁止跨 schema 或非法目标：{$target}"
                    );
                }
                self::extractOwnedTableName($parts[0], $scope, 'COMMENT ON COLUMN');
            } else {
                self::assertIndexNameAllowed($target, $scope);
            }

            return;
        }

        throw new MigrationException(
            "插件 {$scope->namespace} 迁移 SQL 包含禁止或无法可靠解析的语句：" . substr($upper, 0, 64)
        );
    }

    private static function assertNoForbiddenConstructs(string $upper, string $namespace, MigrationDialect $dialect): void
    {
        $forbiddenLeading = '/^(BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK|SAVEPOINT|RELEASE\s+SAVEPOINT|PREPARE\s+TRANSACTION|'
            . 'USE\s|SET\s|RESET\s|ALTER\s+(SYSTEM|DATABASE|ROLE|USER|SCHEMA)|CREATE\s+(DATABASE|ROLE|USER|SCHEMA|EXTENSION|FUNCTION|PROCEDURE|TRIGGER|EVENT|VIEW|MATERIALIZED\s+VIEW|SEQUENCE)|'
            . 'DROP\s+(DATABASE|ROLE|USER|SCHEMA|EXTENSION|FUNCTION|PROCEDURE|TRIGGER|EVENT|VIEW|MATERIALIZED\s+VIEW|SEQUENCE)|'
            . 'GRANT\s|REVOKE\s|DO\s|CALL\s|EXECUTE\s|PREPARE\s|DEALLOCATE\s|LOCK\s|UNLOCK\s|'
            . 'INSERT\s|UPDATE\s|DELETE\s|TRUNCATE\s|MERGE\s|COPY\s|LOAD\s|SELECT\s)/';
        if (preg_match($forbiddenLeading, $upper) === 1) {
            throw new MigrationException(
                "插件 {$namespace} 迁移 SQL 禁止事务控制、会话/库切换、权限变更、动态执行或 DML：" . substr($upper, 0, 64)
            );
        }

        if (preg_match('/\bIF\s+(?:NOT\s+)?EXISTS\b/', $upper) === 1) {
            throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止使用 IF [NOT] EXISTS 伪装可重入");
        }

        if (preg_match('/\bCONCURRENTLY\b/', $upper) === 1) {
            throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止在普通迁移中使用 CONCURRENTLY");
        }

        if (preg_match('/\bSECURITY\s+DEFINER\b/', $upper) === 1) {
            throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止 SECURITY DEFINER");
        }

        if (preg_match('/\bRENAME\s+(?:TO|TABLE)\b/', $upper) === 1) {
            throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止直接 RENAME 表对象");
        }

        if ($dialect === MigrationDialect::Postgres && preg_match('/\bCASCADE\b/', $upper) === 1
            && preg_match('/^DROP\s+TABLE\b/', $upper) === 1) {
            throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止 DROP TABLE ... CASCADE 自动级联删除");
        }
    }

    private static function extractOwnedTableName(string $rawIdentifier, MigrationOwnershipScope $scope, string $context): string
    {
        $unquoted = self::unquoteIdentifier($rawIdentifier);
        if (str_contains($unquoted, '.')) {
            throw new MigrationException(
                "插件 {$scope->namespace} 的 {$context} 禁止跨 schema 或带库前缀引用对象：{$rawIdentifier}"
            );
        }
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/i', $unquoted) !== 1) {
            throw new MigrationException(
                "插件 {$scope->namespace} 的 {$context} 目标表名无法可靠解析：{$rawIdentifier}"
            );
        }
        $table = strtolower($unquoted);
        if (!$scope->allowsTableName($table)) {
            throw new MigrationException(
                "插件 {$scope->namespace} 的 {$context} 越界访问非所属表 {$table}（允许前缀：{$scope->allowedTablePrefix}）"
            );
        }

        return $table;
    }

    private static function assertIndexNameAllowed(string $rawIdentifier, MigrationOwnershipScope $scope): void
    {
        $unquoted = self::unquoteIdentifier($rawIdentifier);
        if (str_contains($unquoted, '.')) {
            throw new MigrationException(
                "插件 {$scope->namespace} 索引操作禁止跨 schema 限定：{$rawIdentifier}"
            );
        }
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/i', $unquoted) !== 1) {
            throw new MigrationException(
                "插件 {$scope->namespace} 索引名无法可靠解析：{$rawIdentifier}"
            );
        }
        $lower = strtolower($unquoted);
        if (str_contains($lower, MigrationOwnershipScope::HOST_TABLE_PREFIX)) {
            throw new MigrationException(
                "插件 {$scope->namespace} 索引名禁止包含宿主前缀：{$unquoted}"
            );
        }
        if (!str_contains($lower, $scope->allowedTablePrefix)) {
            throw new MigrationException(
                "插件 {$scope->namespace} 索引名 {$unquoted} 必须包含本插件前缀 {$scope->allowedTablePrefix}"
            );
        }
    }

    private static function assertReferencesAllowed(string $singleLine, MigrationOwnershipScope $scope, string $selfTable): void
    {
        if (preg_match_all('/\bREFERENCES\s+([^\s(]+)/i', $singleLine, $matches) > 0) {
            foreach ($matches[1] as $rawRef) {
                $refTable = self::extractOwnedTableName($rawRef, $scope, 'FOREIGN KEY REFERENCES');
                if ($refTable === '') {
                    throw new MigrationException("插件 {$scope->namespace} 外键引用表 {$selfTable} 无法解析");
                }
            }
        }
    }

    private static function unquoteIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier, " \t\n\r\0\x0B;");
        if (strlen($trimmed) >= 2) {
            $first = $trimmed[0];
            $last = $trimmed[strlen($trimmed) - 1];
            if (($first === '"' && $last === '"') || ($first === '`' && $last === '`')) {
                return substr($trimmed, 1, -1);
            }
        }

        return $trimmed;
    }

    private static function stripLeadingComments(string $statement): string
    {
        $remaining = ltrim($statement);
        while (true) {
            if (str_starts_with($remaining, '--')) {
                $newline = strpos($remaining, "\n");
                if ($newline === false) {
                    return '';
                }
                $remaining = ltrim(substr($remaining, $newline + 1));
                continue;
            }
            if (str_starts_with($remaining, '#')) {
                $newline = strpos($remaining, "\n");
                if ($newline === false) {
                    return '';
                }
                $remaining = ltrim(substr($remaining, $newline + 1));
                continue;
            }
            if (str_starts_with($remaining, '/*')) {
                $end = strpos($remaining, '*/');
                if ($end === false) {
                    return '';
                }
                $remaining = ltrim(substr($remaining, $end + 2));
                continue;
            }

            return $remaining;
        }
    }
}
