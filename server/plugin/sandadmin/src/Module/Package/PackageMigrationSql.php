<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件包准入阶段的受控迁移 SQL 工具：
 * 语句拆分、结构清单 steps 摘要与插件对象所有权校验。
 * 语义对齐 N02 MigrationSchema / PluginMigrationSqlValidator，但只服务于验包，不执行 SQL。
 */
final class PackageMigrationSql
{
    /** @return list<string> 去掉头尾空白的非空语句；注释并入所属语句 */
    public static function split(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $hasStatement = false;
        $state = 'normal';
        $length = strlen($sql);
        $i = 0;
        while ($i < $length) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($state === 'line_comment') {
                $buffer .= $char;
                if ($char === "\n") {
                    $state = 'normal';
                }
                $i++;
                continue;
            }
            if ($state === 'block_comment') {
                $buffer .= $char;
                if ($char === '*' && $next === '/') {
                    $buffer .= $next;
                    $i += 2;
                    $state = 'normal';
                    continue;
                }
                $i++;
                continue;
            }
            if ($state === 'single' || $state === 'double') {
                $quote = $state === 'single' ? "'" : '"';
                $buffer .= $char;
                if ($char === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $state = 'normal';
                }
                $i++;
                continue;
            }
            if ($state === 'backtick') {
                $buffer .= $char;
                if ($char === '`') {
                    if ($next === '`') {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $state = 'normal';
                }
                $i++;
                continue;
            }

            if ($char === ';') {
                if ($hasStatement) {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                $hasStatement = false;
                $i++;
                continue;
            }
            if ($char === "'") {
                $state = 'single';
                $hasStatement = true;
            } elseif ($char === '"') {
                $state = 'double';
                $hasStatement = true;
            } elseif ($char === '`') {
                $state = 'backtick';
                $hasStatement = true;
            } elseif ($char === '#' || self::isDashCommentStart($sql, $i)) {
                $state = 'line_comment';
            } elseif ($char === '/' && $next === '*') {
                $state = 'block_comment';
            } elseif (!ctype_space($char)) {
                $hasStatement = true;
            }
            $buffer .= $char;
            $i++;
        }
        if ($hasStatement) {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /**
     * 计算结构清单文件条目应登记的步骤清单；不支持/禁止的语句直接抛错。
     *
     * @return list<array{seq: int, kind: string, sha256: string}>
     */
    public static function steps(string $sql): array
    {
        $steps = [];
        foreach (self::split($sql) as $index => $statement) {
            $steps[] = [
                'seq' => $index + 1,
                'kind' => self::statementKind($statement),
                'sha256' => hash('sha256', trim($statement)),
            ];
        }

        return $steps;
    }

    /**
     * 校验整份插件迁移 SQL 只触达已登记对象。空 SQL、无法完整解析或越权都抛错。
     *
     * @param list<string> $ownedObjects table:/sequence:/index:schema.name 形式的登记键
     */
    public static function assertAllowed(string $sql, string $app, string $dialect, array $ownedObjects): void
    {
        $statements = self::split($sql);
        $hasExecutable = false;
        foreach ($statements as $statement) {
            if (self::stripLeadingComments($statement) === '') {
                continue;
            }
            $hasExecutable = true;
            self::assertStatementAllowed($statement, $app, $dialect, $ownedObjects);
        }
        if (!$hasExecutable) {
            self::reject($app, 'empty migration sql');
        }
    }

    /** @param list<string> $ownedObjects */
    private static function assertStatementAllowed(string $statement, string $app, string $dialect, array $ownedObjects): void
    {
        if ($ownedObjects === []) {
            self::reject($app, 'missing ownership registry');
        }
        if (preg_match('/\/\*(?:!|M!)/i', $statement) === 1) {
            self::reject($app, 'executable mysql comment');
        }
        $cleaned = self::stripLeadingComments($statement);
        if (self::hasEmbeddedComment($cleaned)) {
            self::reject($app, 'embedded comment');
        }
        $cleaned = self::stripOneTrailingSemicolon($cleaned, $app);
        $singleLine = preg_replace('/\s+/', ' ', trim($cleaned)) ?? trim($cleaned);
        if ($singleLine === '') {
            self::reject($app, 'empty statement');
        }
        $scanLine = self::maskStringLiterals($singleLine);
        $upper = strtoupper($scanLine);
        self::assertNoForbiddenConstructs($upper, $app);

        if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+/i', '', $singleLine) ?? '';
            [$table, $afterName] = self::consumeIdentifier($rest, $app, 'CREATE TABLE');
            self::assertOwnedTable($table, $app, $ownedObjects, 'CREATE TABLE');
            if (!str_starts_with(ltrim($afterName), '(')) {
                self::reject($app, 'CREATE TABLE shape is not fully parseable');
            }
            self::assertReferencesAllowed($scanLine, $app, $ownedObjects);
            if (preg_match('/\b(?:INHERITS|LIKE|NEXTVAL)\b/i', $scanLine) === 1) {
                self::reject($app, 'CREATE TABLE inheritance/copy/external sequence dependency');
            }

            return;
        }

        if (preg_match('/^ALTER\s+TABLE\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^ALTER\s+TABLE\s+(?:ONLY\s+)?/i', '', $singleLine) ?? '';
            [$table, $actionsText] = self::consumeIdentifier($rest, $app, 'ALTER TABLE');
            self::assertOwnedTable($table, $app, $ownedObjects, 'ALTER TABLE');
            self::assertAlterActionsAllowed($actionsText, $app, $dialect, $ownedObjects);
            self::assertReferencesAllowed($scanLine, $app, $ownedObjects);

            return;
        }

        if (preg_match('/^DROP\s+TABLE\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^DROP\s+TABLE\s+/i', '', $singleLine) ?? '';
            foreach (self::parseIdentifierList($rest, $app, 'DROP TABLE') as $table) {
                self::assertOwnedTable($table, $app, $ownedObjects, 'DROP TABLE');
            }

            return;
        }

        if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+/i', '', $singleLine) ?? '';
            [$index, $afterIndex] = self::consumeIdentifier($rest, $app, 'CREATE INDEX');
            self::assertIndexNameAllowed($index, $app, $ownedObjects, 'CREATE INDEX');
            if (preg_match('/^\s+ON\s+(?:ONLY\s+)?/i', $afterIndex) !== 1) {
                self::reject($app, 'CREATE INDEX misses ON target');
            }
            $tableText = preg_replace('/^\s+ON\s+(?:ONLY\s+)?/i', '', $afterIndex) ?? '';
            [$table] = self::consumeIdentifier($tableText, $app, 'CREATE INDEX');
            self::assertOwnedTable($table, $app, $ownedObjects, 'CREATE INDEX');
            if (preg_match('/\bSELECT\b/i', $scanLine) === 1) {
                self::reject($app, 'CREATE INDEX contains query');
            }

            return;
        }

        if (preg_match('/^DROP\s+INDEX\s+/i', $singleLine) === 1) {
            $rest = preg_replace('/^DROP\s+INDEX\s+/i', '', $singleLine) ?? '';
            if ($dialect === 'mysql') {
                [$index, $afterIndex] = self::consumeIdentifier($rest, $app, 'DROP INDEX');
                self::assertIndexNameAllowed($index, $app, $ownedObjects, 'DROP INDEX');
                if (preg_match('/^\s+ON\s+/i', $afterIndex) !== 1) {
                    self::reject($app, 'mysql DROP INDEX misses explicit ON table');
                }
                $tableText = preg_replace('/^\s+ON\s+/i', '', $afterIndex) ?? '';
                [$table, $afterTable] = self::consumeIdentifier($tableText, $app, 'DROP INDEX');
                if (trim($afterTable) !== '') {
                    self::reject($app, 'DROP INDEX has unparseable tail');
                }
                self::assertOwnedTable($table, $app, $ownedObjects, 'DROP INDEX');

                return;
            }
            foreach (self::parseIdentifierList($rest, $app, 'DROP INDEX') as $index) {
                self::assertIndexNameAllowed($index, $app, $ownedObjects, 'DROP INDEX');
            }

            return;
        }

        if ($dialect === 'pgsql' && preg_match('/^COMMENT\s+ON\s+(TABLE|COLUMN|INDEX)\s+/i', $singleLine, $match) === 1) {
            $kind = strtoupper($match[1]);
            $rest = preg_replace('/^COMMENT\s+ON\s+(?:TABLE|COLUMN|INDEX)\s+/i', '', $singleLine) ?? '';
            if ($kind === 'COLUMN') {
                [$table, $afterTable] = self::consumeIdentifier($rest, $app, 'COMMENT ON COLUMN');
                if (preg_match('/^\s*\.\s*/', $afterTable) !== 1) {
                    self::reject($app, 'COMMENT ON COLUMN target is not fully parseable');
                }
                self::assertOwnedTable($table, $app, $ownedObjects, 'COMMENT ON COLUMN');
            } else {
                [$target, $afterTarget] = self::consumeIdentifier($rest, $app, 'COMMENT ON ' . $kind);
                if (!str_contains($afterTarget, ' IS ')) {
                    self::reject($app, 'COMMENT misses IS value');
                }
                if ($kind === 'TABLE') {
                    self::assertOwnedTable($target, $app, $ownedObjects, 'COMMENT ON TABLE');
                } else {
                    self::assertIndexNameAllowed($target, $app, $ownedObjects, 'COMMENT ON INDEX');
                }
            }

            return;
        }

        self::reject($app, 'forbidden or unparseable statement: ' . substr($upper, 0, 64));
    }

    private static function assertNoForbiddenConstructs(string $upper, string $app): void
    {
        $forbiddenLeading = '/^(BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK|SAVEPOINT|RELEASE\s+SAVEPOINT|PREPARE\s+TRANSACTION|'
            . 'USE\s|SET\s|RESET\s|ALTER\s+(SYSTEM|DATABASE|ROLE|USER|SCHEMA)|CREATE\s+(DATABASE|ROLE|USER|SCHEMA|EXTENSION|FUNCTION|PROCEDURE|TRIGGER|EVENT|VIEW|MATERIALIZED\s+VIEW|SEQUENCE)|'
            . 'DROP\s+(DATABASE|ROLE|USER|SCHEMA|EXTENSION|FUNCTION|PROCEDURE|TRIGGER|EVENT|VIEW|MATERIALIZED\s+VIEW|SEQUENCE)|'
            . 'GRANT\s|REVOKE\s|DO\s|CALL\s|EXECUTE\s|PREPARE\s|DEALLOCATE\s|LOCK\s|UNLOCK\s|'
            . 'INSERT\s|UPDATE\s|DELETE\s|TRUNCATE\s|MERGE\s|COPY\s|LOAD\s|SELECT\s)/';
        if (preg_match($forbiddenLeading, $upper) === 1) {
            self::reject($app, 'transaction/session/privilege/dynamic/DML statement');
        }
        $forbiddenAnywhere = [
            '/\bIF\s+(?:NOT\s+)?EXISTS\b/' => 'IF [NOT] EXISTS',
            '/\bCONCURRENTLY\b/' => 'CONCURRENTLY',
            '/\bSECURITY\s+DEFINER\b/' => 'SECURITY DEFINER',
            '/\bRENAME\b/' => 'RENAME',
            '/\bCASCADE\b/' => 'CASCADE',
            '/\bOWNER\s+TO\b/' => 'OWNER TO',
            '/\bUSING\s+INDEX\b/' => 'USING INDEX',
            '/\bSET\s+SCHEMA\b/' => 'SET SCHEMA',
            '/\bSELECT\b/' => 'embedded SELECT',
            '/\bNEXTVAL\b/' => 'external sequence dependency',
        ];
        foreach ($forbiddenAnywhere as $pattern => $detail) {
            if (preg_match($pattern, $upper) === 1) {
                self::reject($app, 'forbidden construct ' . $detail);
            }
        }
    }

    /** @param list<string> $ownedObjects */
    private static function assertAlterActionsAllowed(string $actionsText, string $app, string $dialect, array $ownedObjects): void
    {
        $actions = self::splitTopLevel($actionsText);
        if ($actions === null || $actions === []) {
            self::reject($app, 'ALTER TABLE action list is not fully parseable');
        }
        foreach ($actions as $action) {
            $action = trim($action);
            if ($action === '') {
                self::reject($app, 'ALTER TABLE empty action');
            }
            $upper = strtoupper(self::maskStringLiterals($action));
            $allowed = preg_match('/^(ADD|DROP|ALTER|MODIFY|CHANGE)\s+COLUMN\b/', $upper) === 1
                || preg_match('/^ADD\s+(?:CONSTRAINT\s+\S+\s+)?(?:PRIMARY\s+KEY|UNIQUE|FOREIGN\s+KEY|CHECK)\b/', $upper) === 1
                || preg_match('/^DROP\s+(?:CONSTRAINT\s+\S+|PRIMARY\s+KEY)\b/', $upper) === 1;
            if ($dialect === 'mysql') {
                $allowed = $allowed || preg_match('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+\S+\s*\(/', $upper) === 1;
                if (preg_match('/^DROP\s+(?:INDEX|KEY)\s+/i', $action) === 1) {
                    $indexText = preg_replace('/^DROP\s+(?:INDEX|KEY)\s+/i', '', $action) ?? '';
                    [$index, $afterIndex] = self::consumeIdentifier($indexText, $app, 'ALTER TABLE DROP INDEX');
                    if (trim($afterIndex) !== '') {
                        self::reject($app, 'ALTER TABLE DROP INDEX is not fully parseable');
                    }
                    self::assertIndexNameAllowed($index, $app, $ownedObjects, 'ALTER TABLE DROP INDEX');
                    $allowed = true;
                }
                if (preg_match('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+/i', $action) === 1) {
                    $indexText = preg_replace('/^ADD\s+(?:UNIQUE\s+)?(?:INDEX|KEY)\s+/i', '', $action) ?? '';
                    [$index] = self::consumeIdentifier($indexText, $app, 'ALTER TABLE ADD INDEX');
                    self::assertIndexNameAllowed($index, $app, $ownedObjects, 'ALTER TABLE ADD INDEX');
                }
            }
            if (!$allowed) {
                self::reject($app, 'ALTER TABLE forbidden action: ' . substr($upper, 0, 64));
            }
        }
    }

    /** @param list<string> $ownedObjects */
    private static function assertOwnedTable(string $rawIdentifier, string $app, array $ownedObjects, string $context): void
    {
        $unquoted = self::unquoteIdentifier($rawIdentifier);
        if (str_contains($unquoted, '.') || preg_match('/^[a-z_][a-z0-9_]{0,62}$/i', $unquoted) !== 1) {
            self::reject($app, $context . ' table identifier is not reliably parseable');
        }
        $table = strtolower($unquoted);
        if (!PluginNamingGuard::allowsTableName($app, $table)) {
            self::reject($app, $context . ' table outside plugin prefix: ' . $table);
        }
        if (!PluginNamingGuard::ownsRegisteredObject($app, 'table', $table, $ownedObjects)) {
            self::reject($app, $context . ' table is not registered as plugin-owned: ' . $table);
        }
    }

    /** @param list<string> $ownedObjects */
    private static function assertIndexNameAllowed(string $rawIdentifier, string $app, array $ownedObjects, string $context): void
    {
        $unquoted = self::unquoteIdentifier($rawIdentifier);
        if (str_contains($unquoted, '.') || preg_match('/^[a-z_][a-z0-9_]{0,62}$/i', $unquoted) !== 1) {
            self::reject($app, $context . ' index identifier is not reliably parseable');
        }
        $lower = strtolower($unquoted);
        if (str_contains($lower, 'sand_system_')) {
            self::reject($app, $context . ' index contains host prefix');
        }
        $prefix = PluginNamingGuard::expectedTablePrefix($app);
        if (!str_contains($lower, $prefix)) {
            self::reject($app, $context . ' index misses plugin prefix');
        }
        if (!PluginNamingGuard::ownsRegisteredObject($app, 'index', $lower, $ownedObjects)) {
            self::reject($app, $context . ' index is not registered as plugin-owned');
        }
    }

    /** @param list<string> $ownedObjects */
    private static function assertReferencesAllowed(string $scanLine, string $app, array $ownedObjects): void
    {
        if (preg_match_all('/\bREFERENCES\s+([^\s(]+)/i', $scanLine, $matches) > 0) {
            foreach ($matches[1] as $rawRef) {
                self::assertOwnedTable($rawRef, $app, $ownedObjects, 'FOREIGN KEY REFERENCES');
            }
        }
    }

    /** @return array{string, string} */
    private static function consumeIdentifier(string $input, string $app, string $context): array
    {
        $input = ltrim($input);
        if (preg_match('/\G("(?:[^"]|"")*"|`(?:[^`]|``)*`|[A-Za-z_][A-Za-z0-9_$]*)/', $input, $match) !== 1) {
            self::reject($app, $context . ' object identifier is not reliably parseable');
        }
        $raw = $match[1];
        $rest = substr($input, strlen($raw));
        $identifier = self::unquoteIdentifier($raw);
        if (str_contains($identifier, '.')) {
            self::reject($app, $context . ' cross-schema object reference');
        }

        return [$identifier, $rest];
    }

    /** @return list<string> */
    private static function parseIdentifierList(string $input, string $app, string $context): array
    {
        $items = [];
        $remaining = $input;
        while (true) {
            [$identifier, $rest] = self::consumeIdentifier($remaining, $app, $context);
            $items[] = $identifier;
            $rest = ltrim($rest);
            if ($rest === '') {
                return $items;
            }
            if (!str_starts_with($rest, ',')) {
                self::reject($app, $context . ' object list tail is not fully parseable');
            }
            $remaining = substr($rest, 1);
            if (trim($remaining) === '') {
                self::reject($app, $context . ' object list ends with comma');
            }
        }
    }

    /** @return list<string>|null */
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
            if ($state !== 'normal') {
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

    private static function statementKind(string $statement): string
    {
        $normalized = self::stripLeadingComments($statement);
        $upper = strtoupper(preg_replace('/\s+/', ' ', trim($normalized)) ?? trim($normalized));
        if (preg_match('/^(BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK|USE\s|SET\s+SESSION|LOAD\s|EXECUTE\s|DO\s|CALL\s)/', $upper) === 1) {
            throw new \RuntimeException('forbidden migration statement');
        }
        if (preg_match('/^CREATE\s+(UNLOGGED\s+)?TABLE\b/', $upper) === 1) {
            return 'create_table';
        }
        if (preg_match('/^ALTER\s+TABLE\b/', $upper) === 1) {
            return 'alter_table';
        }
        if (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\b/', $upper) === 1) {
            return 'create_index';
        }
        if (preg_match('/^COMMENT\s+ON\s+(TABLE|COLUMN|INDEX)\b/', $upper) === 1) {
            return 'comment';
        }
        if (preg_match('/^DROP\s+TABLE\b/', $upper) === 1) {
            return 'drop_table';
        }
        if (preg_match('/^DROP\s+INDEX\b/', $upper) === 1) {
            return 'drop_index';
        }

        throw new \RuntimeException('unsupported migration statement');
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

    private static function maskStringLiterals(string $sql): string
    {
        $result = '';
        $quoted = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if (!$quoted) {
                $result .= $char;
                if ($char === "'") {
                    $quoted = true;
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
                $quoted = false;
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
            if ($state !== 'normal') {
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

    private static function stripOneTrailingSemicolon(string $statement, string $app): string
    {
        $trimmed = trim($statement);
        $masked = self::maskStringLiterals($trimmed);
        if (!str_ends_with($trimmed, ';')) {
            if (str_contains($masked, ';')) {
                self::reject($app, 'multiple statements inside one statement');
            }

            return $trimmed;
        }
        $without = rtrim(substr($trimmed, 0, -1));
        $maskedWithout = rtrim(substr($masked, 0, -1));
        if (str_contains($maskedWithout, ';')) {
            self::reject($app, 'multiple statements inside one statement');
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

    private static function isDashCommentStart(string $sql, int $offset): bool
    {
        if ($sql[$offset] !== '-' || ($sql[$offset + 1] ?? '') !== '-') {
            return false;
        }
        $after = $sql[$offset + 2] ?? '';

        return $after === '' || ctype_space($after) || $after === "\0";
    }

    private static function reject(string $app, string $detail): never
    {
        throw new \RuntimeException(PackageText::message('archive_migration_sql_invalid', [
            'app' => $app,
            'detail' => $detail,
        ]));
    }
}
