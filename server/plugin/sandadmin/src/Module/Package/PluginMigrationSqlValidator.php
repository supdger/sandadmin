<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\SqlStatementSplitter;

/**
 * 插件迁移 SQL 边界校验：只允许声明式结构语句触及本插件表前缀。
 * 校验对象是 MigrationCatalog 冻结的真实字节，不读取插件自声明的结构清单。
 *
 * @phpstan-type SqlToken array{kind: string, text: string}
 */
final class PluginMigrationSqlValidator
{
    private const NAME_PATTERN = '/^[a-z0-9_]+$/';

    /** 可以直接跟括号的语法词与带长度的类型；不在这两张表里的一律当作函数调用拒绝。 */
    private const SYNTAX_WORDS = [
        'CHECK', 'KEY', 'UNIQUE', 'INDEX', 'IN', 'AND', 'OR', 'NOT', 'AS', 'DEFAULT', 'WITH', 'WHERE', 'INCLUDE',
        'USING', 'WHEN', 'THEN', 'ELSE', 'BETWEEN', 'LIKE', 'IS', 'ANY', 'ALL', 'DISTINCT', 'ADD', 'SET', 'ENUM',
        'IDENTITY', 'BY', 'HASH', 'RANGE', 'LIST', 'COLUMNS', 'THAN', 'PARTITION',
        'BTREE', 'GIN', 'GIST', 'SPGIST', 'BRIN', 'HNSW', 'IVFFLAT',
        'VARCHAR', 'CHAR', 'CHARACTER', 'VARYING', 'NUMERIC', 'DECIMAL', 'TIMESTAMP', 'TIMESTAMPTZ', 'TIME', 'TIMETZ',
        'DATETIME', 'INTERVAL', 'BIT', 'VARBIT', 'FLOAT', 'DOUBLE', 'BINARY', 'VARBINARY', 'TEXT', 'BLOB', 'YEAR',
        'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INTEGER', 'BIGINT', 'VECTOR', 'HALFVEC', 'SPARSEVEC',
    ];

    /** 只依赖入参、不读写其他对象的内置函数。 */
    private const PURE_FUNCTIONS = [
        'CURRENT_TIMESTAMP', 'CURRENT_TIME', 'LOCALTIME', 'LOCALTIMESTAMP', 'NOW', 'CLOCK_TIMESTAMP', 'UTC_TIMESTAMP',
        'LOWER', 'UPPER', 'LENGTH', 'CHAR_LENGTH', 'OCTET_LENGTH', 'TRIM', 'BTRIM', 'LTRIM', 'RTRIM', 'SUBSTRING', 'SUBSTR',
        'LEFT', 'RIGHT', 'CONCAT', 'REPLACE', 'COALESCE', 'NULLIF', 'IFNULL', 'IF', 'GREATEST', 'LEAST',
        'ABS', 'ROUND', 'CEIL', 'FLOOR', 'MOD', 'DATE', 'DATE_TRUNC', 'EXTRACT', 'CAST', 'MD5', 'REGEXP_LIKE',
        'JSON_VALID', 'JSON_TYPE', 'JSON_TYPEOF', 'JSONB_TYPEOF', 'JSON_LENGTH', 'JSON_ARRAY_LENGTH', 'JSONB_ARRAY_LENGTH',
        'JSON_EXTRACT', 'JSON_UNQUOTE', 'JSON_ARRAY', 'JSON_OBJECT', 'TO_TSVECTOR', 'GEN_RANDOM_UUID', 'UUID', 'UUID_TO_BIN',
    ];

    /** 这些词后面的名字是表名、索引名或约束名，名字后的括号是列清单。 */
    private const NAME_LEADERS = ['TABLE', 'EXISTS', 'ON', 'ONLY', 'REFERENCES', 'KEY', 'INDEX', 'UNIQUE'];

    private function __construct(
        private readonly string $tablePrefix,
        private readonly MigrationDialect $dialect,
    ) {
    }

    public static function forPlugin(string $app, MigrationDialect $dialect): self
    {
        return new self(PackageCompatGate::tablePrefix($app), $dialect);
    }

    /**
     * @return list<string> 按文件与语句序号定位的问题；空数组表示可进入执行器
     */
    public function catalogProblems(MigrationCatalog $catalog): array
    {
        $problems = [];
        foreach ($catalog->all() as $file) {
            $sources = [['up', $file->name, $file->sql()]];
            if ($file->hasDown()) {
                $sources[] = ['down', (string) $file->downName, $file->downSql()];
            }
            if ($file->hasBackfill()) {
                $sources[] = ['backfill', (string) $file->backfillName, $file->backfillSql()];
            }
            foreach ($sources as [, $source, $sql]) {
                if ($this->dialect === MigrationDialect::Mysql && SqlStatementSplitter::hasExecutableCommentSyntax($sql)) {
                    $problems[] = $source . ': MySQL executable comment syntax is forbidden in plugin migrations';
                    continue;
                }
                try {
                    $statements = SqlStatementSplitter::split($sql, $this->dialect);
                } catch (MigrationException $error) {
                    $problems[] = $source . ': SQL cannot be parsed completely: ' . $error->getMessage();
                    continue;
                }
                foreach ($statements as $index => $statement) {
                    $problem = $this->statementProblem($this->validationTokens($statement));
                    if ($problem !== null) {
                        $problems[] = $source . ' statement ' . ($index + 1) . ': ' . $problem;
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function statementProblem(array $tokens): ?string
    {
        if ($tokens === []) {
            return null;
        }
        foreach ($tokens as $token) {
            if ($token['kind'] === 'invalid') {
                return 'statement uses unsupported quoting or dollar-token syntax';
            }
        }

        return match (self::word($tokens, 0)) {
            'CREATE' => $this->createProblem($tokens) ?? $this->reachProblem($tokens),
            'ALTER' => $this->alterProblem($tokens) ?? $this->reachProblem($tokens),
            'DROP' => $this->dropProblem($tokens) ?? $this->reachProblem($tokens),
            'COMMENT' => $this->commentProblem($tokens),
            default => 'forbidden migration operation: ' . self::operationName($tokens),
        };
    }

    /**
     * 目标表合法仍可能经表达式、级联或存储选项影响别的对象。
     *
     * @param list<SqlToken> $tokens
     */
    private function reachProblem(array $tokens): ?string
    {
        foreach ($tokens as $index => $token) {
            $word = self::word($tokens, $index);
            if ($word === 'SELECT') {
                return 'subquery is forbidden in plugin migrations';
            }
            if ($word === 'CASCADE' && !in_array(self::word($tokens, $index - 1), ['DELETE', 'UPDATE'], true)) {
                return 'CASCADE is forbidden outside foreign key actions';
            }
            if (in_array($word, ['DATA', 'INDEX'], true) && self::isWord($tokens, $index + 1, 'DIRECTORY')) {
                return 'storage directory option is forbidden';
            }
            if ($this->dialect === MigrationDialect::Mysql && $word === 'ENGINE') {
                $engine = self::word($tokens, self::isSymbol($tokens, $index + 1, '=') ? $index + 2 : $index + 1);
                if ($engine !== 'INNODB') {
                    return 'only the InnoDB storage engine is allowed';
                }
            }
            if (self::isSymbol($tokens, $index + 1, '(') && !$this->isCallAllowed($tokens, $index)) {
                return 'expression calls a function outside the allowed list: ' . $token['text'];
            }
        }

        return null;
    }

    /** @param list<SqlToken> $tokens */
    private function isCallAllowed(array $tokens, int $index): bool
    {
        if (!in_array($tokens[$index]['kind'], ['word', 'ident'], true)) {
            return true;
        }
        if (self::isSymbol($tokens, $index - 1, '.')) {
            return false;
        }
        $word = self::word($tokens, $index);
        if ($word !== null && (in_array($word, self::SYNTAX_WORDS, true) || in_array($word, self::PURE_FUNCTIONS, true))) {
            return true;
        }
        if (in_array(self::word($tokens, $index - 1), self::NAME_LEADERS, true)) {
            return true;
        }

        // MySQL 索引列的前缀长度，如 title(20)；PostgreSQL 没有这种写法，不能放过只带数字的函数
        return $this->dialect === MigrationDialect::Mysql
            && preg_match('/^\d+$/', $tokens[$index + 2]['text'] ?? '') === 1
            && self::isSymbol($tokens, $index + 3, ')');
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function createProblem(array $tokens): ?string
    {
        $tableOffset = 1;
        if (self::isWord($tokens, 1, 'UNLOGGED')) {
            $tableOffset = 2;
        }
        if (self::isWord($tokens, $tableOffset, 'TABLE')) {
            return $this->createTableProblem($tokens, $tableOffset + 1);
        }
        $indexOffset = 1;
        if (self::isWord($tokens, 1, 'UNIQUE')) {
            $indexOffset = 2;
        }
        if (self::isWord($tokens, $indexOffset, 'INDEX')) {
            return $this->createIndexProblem($tokens, $indexOffset + 1);
        }

        return 'forbidden migration operation: ' . self::operationName($tokens);
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function createTableProblem(array $tokens, int $offset): ?string
    {
        $offset = $this->skipIfNotExists($tokens, $offset);
        $target = self::readName($tokens, $offset);
        if ($target === null) {
            return 'table creation target is missing or is not a plain identifier';
        }
        if (!$this->isOwnedTable($target['parts'])) {
            return $this->outsideProblem('table', $target['parts']);
        }
        $next = $target['next'];
        if (!self::isSymbol($tokens, $next, '(')) {
            return 'table creation must use an explicit column definition list';
        }
        foreach ($tokens as $index => $token) {
            if ($token['kind'] !== 'word') {
                continue;
            }
            if ($token['text'] === 'REFERENCES') {
                $referenced = self::readName($tokens, $index + 1);
                if ($referenced === null || !$this->isOwnedTable($referenced['parts'])) {
                    return 'foreign key references an object outside the plugin prefix';
                }
                continue;
            }
            if (in_array($token['text'], ['LIKE', 'INHERITS', 'UNION', 'FEDERATED', 'SELECT', 'VALUES', 'EXECUTE'], true)) {
                return 'table creation uses forbidden object-copying or dynamic operation: ' . $token['text'];
            }
            if ($token['text'] === 'PARTITION' && self::isWord($tokens, $index + 1, 'OF')) {
                return 'partition child table creation is forbidden in plugin migrations';
            }
        }

        return null;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function createIndexProblem(array $tokens, int $offset): ?string
    {
        if (self::isWord($tokens, $offset, 'CONCURRENTLY')) {
            ++$offset;
        }
        $offset = $this->skipIfNotExists($tokens, $offset);
        $index = self::readName($tokens, $offset);
        if ($index === null) {
            return 'CREATE INDEX name is missing or is not a plain identifier';
        }
        if (!$this->isOwnedIndex($index['parts'])) {
            return $this->outsideProblem('index', $index['parts']);
        }
        $offset = $index['next'];
        while (self::isWord($tokens, $offset, 'USING')) {
            $method = $tokens[$offset + 1] ?? null;
            if (!is_array($method) || $method['kind'] !== 'word') {
                return 'CREATE INDEX USING clause is malformed';
            }
            $offset += 2;
        }
        if (!self::isWord($tokens, $offset, 'ON')) {
            return 'CREATE INDEX must name its target table with ON';
        }
        ++$offset;
        if (self::isWord($tokens, $offset, 'ONLY')) {
            ++$offset;
        }
        $table = self::readName($tokens, $offset);
        if ($table === null) {
            return 'CREATE INDEX target table is missing or is not a plain identifier';
        }
        if (!$this->isOwnedTable($table['parts'])) {
            return $this->outsideProblem('table', $table['parts']);
        }

        return null;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function alterProblem(array $tokens): ?string
    {
        if (!self::isWord($tokens, 1, 'TABLE')) {
            return 'forbidden migration operation: ' . self::operationName($tokens);
        }
        $offset = 2;
        if (self::isWord($tokens, $offset, 'ONLY')) {
            ++$offset;
        }
        $target = self::readName($tokens, $offset);
        if ($target === null) {
            return 'table alteration target is missing or is not a plain identifier';
        }
        if (!$this->isOwnedTable($target['parts'])) {
            return $this->outsideProblem('table', $target['parts']);
        }
        foreach ($tokens as $index => $token) {
            if ($token['kind'] !== 'word') {
                continue;
            }
            if ($token['text'] === 'REFERENCES') {
                $referenced = self::readName($tokens, $index + 1);
                if ($referenced === null || !$this->isOwnedTable($referenced['parts'])) {
                    return 'foreign key references an object outside the plugin prefix';
                }
                continue;
            }
            if ($token['text'] === 'OWNER' && self::isWord($tokens, $index + 1, 'TO')) {
                return 'table owner change is a forbidden operation';
            }
            if ($token['text'] === 'SET' && self::isWord($tokens, $index + 1, 'SCHEMA')) {
                return 'table schema move is a forbidden operation';
            }
            if ($token['text'] === 'TABLESPACE'
                && in_array(self::word($tokens, $index - 1), ['SET', 'DISCARD', 'IMPORT'], true)) {
                return 'tablespace operations are forbidden';
            }
            if (in_array($token['text'], ['ATTACH', 'DETACH', 'EXCHANGE'], true)
                && self::isWord($tokens, $index + 1, 'PARTITION')) {
                return 'table partition operation is forbidden: ' . $token['text'];
            }
            if ($token['text'] === 'INHERIT') {
                return 'table inheritance operation is forbidden';
            }
            if ($token['text'] === 'RENAME') {
                $rename = $this->renameProblem($tokens, $index);
                if ($rename !== null) {
                    return $rename;
                }
            }
        }

        return null;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function renameProblem(array $tokens, int $index): ?string
    {
        $offset = $index + 1;
        if (self::isWord($tokens, $offset, 'COLUMN')
            || self::isWord($tokens, $offset, 'CONSTRAINT')
            || self::isWord($tokens, $offset, 'INDEX')) {
            return null;
        }
        if (!self::isWord($tokens, $offset, 'TO') && !self::isWord($tokens, $offset, 'AS')) {
            return 'table rename shape is unsupported';
        }
        $target = self::readName($tokens, $offset + 1);
        if ($target === null) {
            return 'table rename target is missing or is not a plain identifier';
        }
        if (!$this->isOwnedTable($target['parts'])) {
            return 'table rename target escapes the plugin prefix: ' . implode('.', $target['parts']);
        }

        return null;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function dropProblem(array $tokens): ?string
    {
        if (self::isWord($tokens, 1, 'TABLE')) {
            return $this->dropTableProblem($tokens);
        }
        if (self::isWord($tokens, 1, 'INDEX')) {
            return $this->dropIndexProblem($tokens);
        }

        return 'forbidden migration operation: ' . self::operationName($tokens);
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function dropTableProblem(array $tokens): ?string
    {
        $offset = 2;
        if (self::isWord($tokens, $offset, 'IF') && self::isWord($tokens, $offset + 1, 'EXISTS')) {
            $offset += 2;
        }
        $seen = false;
        while ($offset < count($tokens)) {
            $target = self::readName($tokens, $offset);
            if ($target === null) {
                break;
            }
            $seen = true;
            if (!$this->isOwnedTable($target['parts'])) {
                return $this->outsideProblem('table', $target['parts']);
            }
            $offset = $target['next'];
            if (!self::isSymbol($tokens, $offset, ',')) {
                break;
            }
            ++$offset;
        }
        if (!$seen) {
            return 'table drop target is missing or is not a plain identifier';
        }
        for ($index = $offset; $index < count($tokens); $index++) {
            if (!self::isWord($tokens, $index, 'CASCADE') && !self::isWord($tokens, $index, 'RESTRICT')) {
                return 'table drop uses unsupported trailing syntax';
            }
        }

        return null;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function dropIndexProblem(array $tokens): ?string
    {
        if ($this->dialect === MigrationDialect::Mysql) {
            $index = self::readName($tokens, 2);
            if ($index === null) {
                return 'DROP INDEX name is missing or is not a plain identifier';
            }
            $offset = $index['next'];
            if (!self::isWord($tokens, $offset, 'ON')) {
                return 'MySQL DROP INDEX must name its target table with ON';
            }
            $table = self::readName($tokens, $offset + 1);
            if ($table === null) {
                return 'DROP INDEX target table is missing or is not a plain identifier';
            }
            if (!$this->isOwnedTable($table['parts'])) {
                return $this->outsideProblem('table', $table['parts']);
            }

            return null;
        }

        $offset = 2;
        if (self::isWord($tokens, $offset, 'CONCURRENTLY')) {
            ++$offset;
        }
        if (self::isWord($tokens, $offset, 'IF') && self::isWord($tokens, $offset + 1, 'EXISTS')) {
            $offset += 2;
        }
        $seen = false;
        while ($offset < count($tokens)) {
            $index = self::readName($tokens, $offset);
            if ($index === null) {
                break;
            }
            $seen = true;
            if (!$this->isOwnedIndex($index['parts'])) {
                return $this->outsideProblem('index', $index['parts']);
            }
            $offset = $index['next'];
            if (!self::isSymbol($tokens, $offset, ',')) {
                break;
            }
            ++$offset;
        }
        if (!$seen) {
            return 'DROP INDEX target is missing or is not a plain identifier';
        }
        for ($position = $offset; $position < count($tokens); $position++) {
            if (!self::isWord($tokens, $position, 'CASCADE') && !self::isWord($tokens, $position, 'RESTRICT')) {
                return 'DROP INDEX uses unsupported trailing syntax';
            }
        }

        return null;
    }

    /**
     * @param list<SqlToken> $tokens
     */
    private function commentProblem(array $tokens): ?string
    {
        if (!self::isWord($tokens, 1, 'ON')) {
            return 'forbidden migration operation: ' . self::operationName($tokens);
        }
        if (self::isWord($tokens, 2, 'TABLE')) {
            $target = self::readName($tokens, 3);
            if ($target === null) {
                return 'COMMENT target table is missing or is not a plain identifier';
            }

            return $this->isOwnedTable($target['parts']) ? null : $this->outsideProblem('table', $target['parts']);
        }
        if (self::isWord($tokens, 2, 'INDEX')) {
            $target = self::readName($tokens, 3);
            if ($target === null) {
                return 'COMMENT target index is missing or is not a plain identifier';
            }

            return $this->isOwnedIndex($target['parts']) ? null : $this->outsideProblem('index', $target['parts']);
        }
        if (self::isWord($tokens, 2, 'COLUMN')) {
            $target = self::readName($tokens, 3);
            if ($target === null || count($target['parts']) !== 2) {
                return 'COMMENT target column must use the unqualified form table.column';
            }
            if (!$this->isOwnedTable([$target['parts'][0]])) {
                return $this->outsideProblem('table', [$target['parts'][0]]);
            }

            return null;
        }

        return 'COMMENT ON target type is forbidden in plugin migrations';
    }

    /**
     * 只保留校验所需 token：字符串正文不参与关键字识别，注释与空白被剔除。
     *
     * @return list<SqlToken>
     */
    private function validationTokens(string $sql): array
    {
        $tokens = [];
        foreach (SqlStatementSplitter::lex($sql, $this->dialect) as $token) {
            if ($token['kind'] === 'whitespace' || $token['kind'] === 'comment') {
                continue;
            }
            $tokens[] = ['kind' => $token['kind'], 'text' => $token['kind'] === 'word' ? strtoupper($token['text']) : $token['text']];
        }

        return $tokens;
    }

    /**
     * 读取点分标识符。未引用标识符按 SQL 的大小写折叠规则归一；
     * 引用标识符保持原样，含点号、空白或大写绕行的名字不会通过前缀校验。
     *
     * @param list<SqlToken> $tokens
     * @return array{parts: list<string>, next: int}|null
     */
    private static function readName(array $tokens, int $offset): ?array
    {
        $parts = [];
        $position = $offset;
        $expectsName = true;
        while (true) {
            $token = $tokens[$position] ?? null;
            if (!is_array($token) || !in_array($token['kind'], ['word', 'ident'], true)) {
                break;
            }
            $name = $token['kind'] === 'word' ? strtolower($token['text']) : $token['text'];
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                return null;
            }
            $parts[] = $name;
            ++$position;
            $expectsName = false;
            if (!self::isSymbol($tokens, $position, '.')) {
                break;
            }
            ++$position;
            $expectsName = true;
        }

        return $parts === [] || $expectsName ? null : ['parts' => $parts, 'next' => $position];
    }

    /** @param list<SqlToken> $tokens */
    private static function isWord(array $tokens, int $offset, string $word): bool
    {
        return self::word($tokens, $offset) === $word;
    }

    /** @param list<SqlToken> $tokens */
    private static function word(array $tokens, int $offset): ?string
    {
        $token = $tokens[$offset] ?? null;

        return is_array($token) && $token['kind'] === 'word' ? $token['text'] : null;
    }

    /** @param list<SqlToken> $tokens */
    private static function isSymbol(array $tokens, int $offset, string $symbol): bool
    {
        $token = $tokens[$offset] ?? null;

        return is_array($token) && $token['kind'] === 'symbol' && $token['text'] === $symbol;
    }

    /** @param list<SqlToken> $tokens */
    private function skipIfNotExists(array $tokens, int $offset): int
    {
        if (self::isWord($tokens, $offset, 'IF')
            && self::isWord($tokens, $offset + 1, 'NOT')
            && self::isWord($tokens, $offset + 2, 'EXISTS')) {
            return $offset + 3;
        }

        return $offset;
    }

    /** @param list<string> $parts */
    private function isOwnedTable(array $parts): bool
    {
        return count($parts) === 1 && str_starts_with($parts[0], $this->tablePrefix);
    }

    /** @param list<string> $parts */
    private function isOwnedIndex(array $parts): bool
    {
        if (count($parts) !== 1) {
            return false;
        }
        $name = $parts[0];
        foreach (['', 'ix_', 'uk_', 'pk_'] as $prefix) {
            if (str_starts_with($name, $prefix . $this->tablePrefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $parts */
    private function outsideProblem(string $kind, array $parts): string
    {
        return $kind . ' object is qualified or outside plugin prefix '
            . $this->tablePrefix . ': ' . implode('.', $parts);
    }

    /** @param list<SqlToken> $tokens */
    private static function operationName(array $tokens): string
    {
        $words = [];
        foreach ($tokens as $token) {
            if ($token['kind'] !== 'word') {
                break;
            }
            $words[] = $token['text'];
            if (count($words) === 4) {
                break;
            }
        }

        return $words === [] ? 'unrecognized statement' : implode(' ', $words);
    }
}
