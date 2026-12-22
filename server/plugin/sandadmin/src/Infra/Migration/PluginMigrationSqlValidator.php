<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 插件迁移 SQL 许可范围校验器（P0-08）：
 * 只允许能完整识别目标与依赖的声明式 DDL；多对象 DROP 逐个核验，索引和表必须
 * 同时通过插件前缀与审定对象登记，无法完整解析、夹带注释绕写或多语句的 SQL 一律拒绝。
 */
final class PluginMigrationSqlValidator
{
    /** 校验整份插件迁移 SQL；不合规直接抛 MigrationException。 */
    public static function assertAllowed(string $sql, MigrationOwnershipScope $scope, MigrationDialect $dialect, ?PluginMigrationTargetVerifier $targetVerifier = null): void
    {
        if ($scope->isHost()) {
            return;
        }
        $statements = SqlStatementSplitter::split($sql);
        $hasExecutableStatement = false;
        foreach ($statements as $statement) {
            if (self::stripLeadingComments($statement) === '') {
                continue;
            }
            $hasExecutableStatement = true;
            self::assertStatementAllowed($statement, $scope, $dialect, $targetVerifier);
        }
        if (!$hasExecutableStatement) {
            throw new MigrationException("插件 {$scope->namespace} 迁移文件不包含有效 SQL 语句");
        }
    }

    public static function assertStatementAllowed(
        string $statement,
        MigrationOwnershipScope $scope,
        MigrationDialect $dialect,
        ?PluginMigrationTargetVerifier $targetVerifier = null,
    ): void {
        if ($scope->isHost()) {
            return;
        }
        if (!$scope->hasOwnershipRegistry()) {
            throw new MigrationException("插件 {$scope->namespace} 缺少审定对象所有权登记，禁止执行迁移 SQL");
        }

        if (preg_match('/\/\*(?:!|M!)/i', $statement) === 1) {
            throw new MigrationException("插件 {$scope->namespace} 迁移 SQL 禁止 MySQL 可执行注释绕写");
        }
        $cleaned = self::stripLeadingComments($statement);
        if (self::hasEmbeddedComment($cleaned)) {
            throw new MigrationException("插件 {$scope->namespace} 迁移 SQL 禁止在语句内部夹带注释绕写");
        }
        $cleaned = self::stripOneTrailingSemicolon($cleaned, $scope->namespace);
        $singleLine = preg_replace('/\s+/', ' ', trim($cleaned)) ?? trim($cleaned);
        if ($singleLine === '') {
            throw new MigrationException("插件 {$scope->namespace} 迁移包含空语句");
        }
        $scanLine = self::maskStringLiterals($singleLine);
        $upper = strtoupper($scanLine);

        self::assertNoForbiddenConstructs($upper, $scope->namespace);

        if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+/i', '', $singleLine) ?? '';
            [$table, $afterName] = self::consumeIdentifier($rest, $scope, 'CREATE TABLE');
            self::extractOwnedTableName($table, $scope, 'CREATE TABLE', $targetVerifier);
            if (!str_starts_with(ltrim($afterName), '(')) {
                throw new MigrationException("插件 {$scope->namespace} 的 CREATE TABLE 形态无法完整解析");
            }
            self::assertReferencesAllowed($scanLine, $scope, $targetVerifier);
            if (preg_match('/\b(?:INHERITS|LIKE|NEXTVAL)\b/i', $scanLine) === 1) {
                throw new MigrationException("插件 {$scope->namespace} 的 CREATE TABLE 禁止继承、复制或外部序列依赖");
            }

            return;
        }

        if (preg_match('/^ALTER\s+TABLE\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^ALTER\s+TABLE\s+(?:ONLY\s+)?/i', '', $singleLine) ?? '';
            [$table, $actionsText] = self::consumeIdentifier($rest, $scope, 'ALTER TABLE');
            self::extractOwnedTableName($table, $scope, 'ALTER TABLE', $targetVerifier);
            self::assertAlterActionsAllowed($actionsText, $scope, $dialect, $targetVerifier);
            self::assertReferencesAllowed($scanLine, $scope, $targetVerifier);

            return;
        }

        if (preg_match('/^DROP\s+TABLE\s+/i', $singleLine, $match) === 1) {
            $rest = preg_replace('/^DROP\s+TABLE\s+/i', '', $singleLine) ?? '';
            foreach (self::parseIdentifierList($rest, $scope, 'DROP TABLE') as $table) {
                self::extractOwnedTableName($table, $scope, 'DROP TABLE', $targetVerifier);
            }

            return;
        }

        if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+/i', '', $singleLine) ?? '';
            [$index, $afterIndex] = self::consumeIdentifier($rest, $scope, 'CREATE INDEX');
            self::assertIndexNameAllowed($index, $scope, 'CREATE INDEX', $targetVerifier);
            if (preg_match('/^\s+ON\s+(?:ONLY\s+)?/i', $afterIndex) !== 1) {
                throw new MigrationException("插件 {$scope->namespace} 的 CREATE INDEX 缺少 ON 目标表，无法完整解析");
            }
            $tableText = preg_replace('/^\s+ON\s+(?:ONLY\s+)?/i', '', $afterIndex) ?? '';
            [$table] = self::consumeIdentifier($tableText, $scope, 'CREATE INDEX');
            self::extractOwnedTableName($table, $scope, 'CREATE INDEX', $targetVerifier);
            if (preg_match('/\bSELECT\b/i', $scanLine) === 1) {
                throw new MigrationException("插件 {$scope->namespace} 的 CREATE INDEX 禁止夹带查询");
            }

            return;
        }

        if (preg_match('/^DROP\s+INDEX\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^DROP\s+INDEX\s+/i', '', $singleLine) ?? '';
            if ($dialect === MigrationDialect::Mysql) {
                [$index, $afterIndex] = self::consumeIdentifier($rest, $scope, 'DROP INDEX');
                self::assertIndexNameAllowed($index, $scope, 'DROP INDEX', $targetVerifier);
                if (preg_match('/^\s+ON\s+/i', $afterIndex) !== 1) {
                    throw new MigrationException("插件 {$scope->namespace} 的 MySQL DROP INDEX 必须显式给出 ON 目标表");
                }
                $tableText = preg_replace('/^\s+ON\s+/i', '', $afterIndex) ?? '';
                [$table, $afterTable] = self::consumeIdentifier($tableText, $scope, 'DROP INDEX');
                if (trim($afterTable) !== '') {
                    throw new MigrationException("插件 {$scope->namespace} 的 DROP INDEX 尾部存在无法解析的内容");
                }
                self::extractOwnedTableName($table, $scope, 'DROP INDEX', $targetVerifier);

                return;
            }
            foreach (self::parseIdentifierList($rest, $scope, 'DROP INDEX') as $index) {
                self::assertIndexNameAllowed($index, $scope, 'DROP INDEX', $targetVerifier);
            }

            return;
        }

        if ($dialect === MigrationDialect::Postgres
            && preg_match('/^COMMENT\s+ON\s+(TABLE|COLUMN|INDEX)\s+/i', $singleLine, $match) === 1) {
            $kind = strtoupper($match[1]);
            $rest = preg_replace('/^COMMENT\s+ON\s+(?:TABLE|COLUMN|INDEX)\s+/i', '', $singleLine) ?? '';
            if ($kind === 'COLUMN') {
                [$table, $afterTable] = self::consumeIdentifier($rest, $scope, 'COMMENT ON COLUMN');
                if (preg_match('/^\s*\.\s*/', $afterTable) !== 1) {
                    throw new MigrationException("插件 {$scope->namespace} 的 COMMENT ON COLUMN 目标无法完整解析");
                }
                self::extractOwnedTableName($table, $scope, 'COMMENT ON COLUMN', $targetVerifier);
            } else {
                [$target, $afterTarget] = self::consumeIdentifier($rest, $scope, 'COMMENT ON ' . $kind);
                if (!str_contains($afterTarget, ' IS ')) {
                    throw new MigrationException("插件 {$scope->namespace} 的 COMMENT ON {$kind} 缺少 IS 值");
                }
                if ($kind === 'TABLE') {
                    self::extractOwnedTableName($target, $scope, 'COMMENT ON TABLE', $targetVerifier);
                } else {
                    self::assertIndexNameAllowed($target, $scope, 'COMMENT ON INDEX', $targetVerifier);
                }
            }

            return;
        }

        throw new MigrationException(
            "插件 {$scope->namespace} 迁移 SQL 包含禁止或无法可靠解析的语句：" . substr($upper, 0, 64)
        );
    }

    private static function assertNoForbiddenConstructs(string $upper, string $namespace): void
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
        $forbiddenAnywhere = [
            '/\bIF\s+(?:NOT\s+)?EXISTS\b/' => '禁止使用 IF [NOT] EXISTS 伪装可重入',
            '/\bCONCURRENTLY\b/' => '禁止在普通迁移中使用 CONCURRENTLY',
            '/\bSECURITY\s+DEFINER\b/' => '禁止 SECURITY DEFINER',
            '/\bRENAME\b/' => '禁止直接 RENAME 对象或列',
            '/\bCASCADE\b/' => '禁止 CASCADE 隐式级联变更',
            '/\bOWNER\s+TO\b/' => '禁止变更数据库对象所有者',
            '/\bUSING\s+INDEX\b/' => '禁止接管或复用既有索引对象',
            '/\bSET\s+SCHEMA\b/' => '禁止迁移对象到其他 schema',
            '/\bSELECT\b/' => '禁止在 DDL 中夹带查询或复制数据',
        ];
        foreach ($forbiddenAnywhere as $pattern => $message) {
            if (preg_match($pattern, $upper) === 1) {
                throw new MigrationException("插件 {$namespace} 迁移 SQL {$message}");
            }
        }
    }

    private static function assertAlterActionsAllowed(
        string $actionsText,
        MigrationOwnershipScope $scope,
        MigrationDialect $dialect,
        ?PluginMigrationTargetVerifier $targetVerifier,
    ): void {
        $actions = self::splitTopLevel($actionsText);
        if ($actions === null || $actions === []) {
            throw new MigrationException("插件 {$scope->namespace} 的 ALTER TABLE 动作列表无法完整解析");
        }
        foreach ($actions as $action) {
            $action = trim($action);
            if ($action === '') {
                throw new MigrationException("插件 {$scope->namespace} 的 ALTER TABLE 包含空动作");
            }
            $upper = strtoupper(self::maskStringLiterals($action));
            $allowed = preg_match('/^(ADD|DROP|ALTER|MODIFY|CHANGE)\s+COLUMN\b/', $upper) === 1
                || preg_match('/^ADD\s+(?:CONSTRAINT\s+\S+\s+)?(?:PRIMARY\s+KEY|UNIQUE|FOREIGN\s+KEY|CHECK)\b/', $upper) === 1
                || preg_match('/^DROP\s+(?:CONSTRAINT\s+\S+|PRIMARY\s+KEY)\b/', $upper) === 1;
            if ($dialect === MigrationDialect::Mysql) {
                $allowed = $allowed || preg_match('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+\S+\s*\(/', $upper) === 1;
                if (preg_match('/^DROP\s+(?:INDEX|KEY)\s+/i', $action) === 1) {
                    $indexText = preg_replace('/^DROP\s+(?:INDEX|KEY)\s+/i', '', $action) ?? '';
                    [$index, $afterIndex] = self::consumeIdentifier($indexText, $scope, 'ALTER TABLE DROP INDEX');
                    if (trim($afterIndex) !== '') {
                        throw new MigrationException("插件 {$scope->namespace} 的 ALTER TABLE DROP INDEX 无法完整解析");
                    }
                    self::assertIndexNameAllowed($index, $scope, 'ALTER TABLE DROP INDEX', $targetVerifier);
                    $allowed = true;
                }
                if (preg_match('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+/i', $action) === 1) {
                    $indexText = preg_replace('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+/i', '', $action) ?? '';
                    [$index] = self::consumeIdentifier($indexText, $scope, 'ALTER TABLE ADD INDEX');
                    self::assertIndexNameAllowed($index, $scope, 'ALTER TABLE ADD INDEX', $targetVerifier);
                }
            }
            if (!$allowed) {
                throw new MigrationException("插件 {$scope->namespace} 的 ALTER TABLE 动作禁止或无法完整解析：" . substr($upper, 0, 64));
            }
        }
    }

    private static function extractOwnedTableName(string $rawIdentifier, MigrationOwnershipScope $scope, string $context, ?PluginMigrationTargetVerifier $targetVerifier = null): string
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
        if (!$scope->ownsRegisteredObject('table', $table)) {
            throw new MigrationException(
                "插件 {$scope->namespace} 的 {$context} 目标表 {$table} 未登记为本插件所有，禁止执行"
            );
        }
        if ($targetVerifier !== null) {
            $targetVerifier->assertTarget('table', $table, $context);
        }

        return $table;
    }

    private static function assertIndexNameAllowed(string $rawIdentifier, MigrationOwnershipScope $scope, string $context, ?PluginMigrationTargetVerifier $targetVerifier = null): void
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
        if (!$scope->ownsRegisteredObject('index', $lower)) {
            throw new MigrationException(
                "插件 {$scope->namespace} 索引 {$unquoted} 未登记为本插件所有，禁止执行"
            );
        }
        if ($targetVerifier !== null) {
            $targetVerifier->assertTarget('index', $lower, $context);
        }
    }

    private static function assertReferencesAllowed(string $scanLine, MigrationOwnershipScope $scope, ?PluginMigrationTargetVerifier $targetVerifier): void
    {
        if (preg_match_all('/\bREFERENCES\s+([^\s(]+)/i', $scanLine, $matches) > 0) {
            foreach ($matches[1] as $rawRef) {
                self::extractOwnedTableName($rawRef, $scope, 'FOREIGN KEY REFERENCES', $targetVerifier);
            }
        }
    }

    /**
     * @return array{string, string} [识别出的裸标识符, 剩余文本]
     */
    private static function consumeIdentifier(string $input, MigrationOwnershipScope $scope, string $context): array
    {
        $input = ltrim($input);
        if (preg_match('/\G("(?:[^"]|"")*"|`(?:[^`]|``)*`|[A-Za-z_][A-Za-z0-9_$]*)/', $input, $match) !== 1) {
            throw new MigrationException("插件 {$scope->namespace} 的 {$context} 目标对象无法可靠解析");
        }
        $raw = $match[1];
        $rest = substr($input, strlen($raw));
        $identifier = self::unquoteIdentifier($raw);
        if (str_contains($identifier, '.')) {
            throw new MigrationException("插件 {$scope->namespace} 的 {$context} 禁止跨 schema 或带库前缀引用对象：{$raw}");
        }

        return [$identifier, $rest];
    }

    /**
     * 只接受「标识符, 标识符」直到结尾的完整对象列表；任何尾部选项或第二段语法都视为不可解析。
     *
     * @return list<string>
     */
    private static function parseIdentifierList(string $input, MigrationOwnershipScope $scope, string $context): array
    {
        $items = [];
        $remaining = $input;
        while (true) {
            [$identifier, $rest] = self::consumeIdentifier($remaining, $scope, $context);
            $items[] = $identifier;
            $rest = ltrim($rest);
            if ($rest === '') {
                return $items;
            }
            if (!str_starts_with($rest, ',')) {
                throw new MigrationException("插件 {$scope->namespace} 的 {$context} 对象列表尾部无法完整解析");
            }
            $remaining = substr($rest, 1);
            if (trim($remaining) === '') {
                throw new MigrationException("插件 {$scope->namespace} 的 {$context} 对象列表以逗号结尾");
            }
        }
    }

    /**
     * 按括号与引号拆分顶层逗号；括号不闭合或引号不闭合返回 null。
     *
     * @return list<string>|null
     */
    private static function splitTopLevel(string $input): ?array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $state = 'normal';
        $length = strlen($input);
        for ($i = 0; $i < $length; ++$i) {
            $char = $input[$i];
            $next = $i + 1 < $length ? $input[$i + 1] : '';
            if ($state === 'single' || $state === 'double' || $state === 'backtick') {
                $quote = $state === 'single' ? "'" : ($state === 'double' ? '"' : '`');
                $buffer .= $char;
                if ($char === '\\' && $state === 'single' && $next !== '') {
                    $buffer .= $next;
                    ++$i;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        $buffer .= $next;
                        ++$i;
                        continue;
                    }
                    $state = 'normal';
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $state = $char === "'" ? 'single' : ($char === '"' ? 'double' : 'backtick');
                $buffer .= $char;
                continue;
            }
            if ($char === '(') {
                ++$depth;
            } elseif ($char === ')') {
                --$depth;
                if ($depth < 0) {
                    return null;
                }
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        if ($depth !== 0 || $state !== 'normal') {
            return null;
        }
        $parts[] = $buffer;

        return $parts;
    }

    private static function unquoteIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier, " \t\n\r\0\x0B;");
        if (strlen($trimmed) >= 2) {
            $first = $trimmed[0];
            $last = $trimmed[strlen($trimmed) - 1];
            if (($first === '"' && $last === '"') || ($first === '`' && $last === '`')) {
                return str_replace($first . $first, $first, substr($trimmed, 1, -1));
            }
        }

        return $trimmed;
    }

    /** 单引号字符串内容替换为等长空白，避免注释文本触发 SQL 关键字判断。 */
    private static function maskStringLiterals(string $sql): string
    {
        $result = '';
        $inString = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if (!$inString) {
                $result .= $char;
                if ($char === "'") {
                    $inString = true;
                }
                continue;
            }
            if ($char === "'" && $next === "'") {
                $result .= '  ';
                ++$i;
                continue;
            }
            if ($char === "'") {
                $result .= "'";
                $inString = false;
                continue;
            }
            $result .= ctype_space($char) ? $char : ' ';
        }

        return $result;
    }

    private static function hasEmbeddedComment(string $sql): bool
    {
        $state = 'normal';
        $length = strlen($sql);
        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($state === 'single' || $state === 'double' || $state === 'backtick') {
                $quote = $state === 'single' ? "'" : ($state === 'double' ? '"' : '`');
                if ($char === '\\' && $state === 'single' && $next !== '') {
                    ++$i;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        ++$i;
                        continue;
                    }
                    $state = 'normal';
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $state = $char === "'" ? 'single' : ($char === '"' ? 'double' : 'backtick');
                continue;
            }
            if ($char === '#' || ($char === '/' && $next === '*')) {
                return true;
            }
            if ($char === '-' && $next === '-') {
                $afterDash = $i + 2 < $length ? $sql[$i + 2] : '';
                if ($afterDash === '' || ctype_space($afterDash)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function stripOneTrailingSemicolon(string $statement, string $namespace): string
    {
        $trimmed = trim($statement);
        $masked = self::maskStringLiterals($trimmed);
        if (!str_ends_with($trimmed, ';')) {
            if (str_contains($masked, ';')) {
                throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止在单条语句内夹带多语句");
            }

            return $trimmed;
        }
        $without = rtrim(substr($trimmed, 0, -1));
        $maskedWithout = rtrim(substr($masked, 0, -1));
        if (str_contains($maskedWithout, ';')) {
            throw new MigrationException("插件 {$namespace} 迁移 SQL 禁止在单条语句内夹带多语句");
        }

        return $without;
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
