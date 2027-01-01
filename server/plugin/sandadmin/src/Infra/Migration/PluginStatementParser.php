<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 插件 DDL 的白名单语法解析器：从首个词一直解析到语句结尾，
 * 任何未列入文法的词、限定名、函数或类型都拒绝，不做黑名单匹配。
 */
final class PluginStatementParser
{
    private const POSTGRES_TYPES = [
        'smallint', 'int2', 'integer', 'int', 'int4', 'bigint', 'int8', 'smallserial', 'serial', 'bigserial',
        'decimal', 'numeric', 'real', 'float4', 'float8', 'boolean', 'bool', 'varchar', 'char', 'character',
        'text', 'bytea', 'date', 'time', 'timetz', 'timestamp', 'timestamptz', 'interval', 'uuid',
        'json', 'jsonb', 'inet', 'cidr', 'tsvector',
    ];

    private const MYSQL_TYPES = [
        'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double',
        'bit', 'bool', 'boolean', 'char', 'varchar', 'binary', 'varbinary', 'tinytext', 'text', 'mediumtext',
        'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'date', 'datetime', 'timestamp', 'time',
        'year', 'json', 'enum', 'set', 'signed', 'unsigned',
    ];

    /** 两库都按不可变或语句级稳定函数收录，不含序列、文件、网络与动态执行入口。 */
    private const SHARED_FUNCTIONS = [
        'lower', 'upper', 'length', 'char_length', 'octet_length', 'trim', 'ltrim', 'rtrim', 'left', 'right', 'substr',
        'coalesce', 'nullif', 'greatest', 'least', 'abs', 'round', 'floor', 'ceil', 'mod', 'md5', 'now',
    ];

    private const POSTGRES_FUNCTIONS = [
        'btrim', 'gen_random_uuid', 'jsonb_typeof', 'json_typeof', 'jsonb_array_length', 'json_array_length',
        'cardinality', 'array_length', 'date_trunc',
    ];

    private const MYSQL_FUNCTIONS = [
        'json_valid', 'json_type', 'json_length', 'json_extract', 'json_unquote', 'json_object', 'json_array',
        'concat', 'if', 'ifnull', 'uuid', 'uuid_to_bin', 'regexp_like', 'date', 'year', 'month',
    ];

    private const TIME_KEYWORDS = [
        'current_timestamp', 'current_date', 'current_time', 'localtime', 'localtimestamp',
    ];

    private const EXPRESSION_KEYWORDS = [
        'and', 'or', 'not', 'is', 'null', 'true', 'false', 'unknown', 'in', 'between', 'like', 'ilike', 'similar',
        'to', 'escape', 'regexp', 'rlike', 'case', 'when', 'then', 'else', 'end', 'any', 'all', 'some', 'array',
        'distinct', 'from', 'div', 'xor', 'isnull', 'notnull',
    ];

    /** 表达式里出现即说明夹带了查询、会话身份或显式运算符解析。 */
    private const BLOCKED_KEYWORDS = [
        'select', 'table', 'values', 'with', 'exists', 'over', 'filter', 'within', 'collate', 'operator',
        'user', 'current_user', 'session_user', 'system_user', 'current_role', 'current_schema', 'current_catalog',
        'default', 'interval', 'binary', 'match', 'using', 'at', 'row',
    ];

    private const OPERATOR_CLASSES = [
        'text_ops', 'text_pattern_ops', 'varchar_ops', 'varchar_pattern_ops', 'bpchar_ops', 'bpchar_pattern_ops',
        'int2_ops', 'int4_ops', 'int8_ops', 'numeric_ops', 'uuid_ops', 'timestamptz_ops', 'inet_ops', 'array_ops',
        'jsonb_ops', 'jsonb_path_ops', 'tsvector_ops',
    ];

    /** @var list<SqlToken> */
    private array $tokens = [];
    private int $cursor = 0;
    private string $context = '';

    /** @param list<SqlToken> $tokens 单条语句的词法单元 */
    public function __construct(
        array $tokens,
        private readonly MigrationOwnershipScope $scope,
        private readonly MigrationDialect $dialect,
        private readonly ?PluginTargetVerifier $targetVerifier = null,
    ) {
        $hasComment = false;
        foreach ($tokens as $token) {
            if ($token->kind === SqlToken::EXECUTABLE || str_starts_with($token->text, '/*!')) {
                throw $this->failure('禁止 MySQL 可执行注释绕写');
            }
            if ($token->kind === SqlToken::COMMENT) {
                $hasComment = $this->tokens !== [];
                continue;
            }
            if ($token->kind === SqlToken::SPACE) {
                continue;
            }
            if ($hasComment) {
                throw $this->failure('禁止在语句内部夹带注释绕写');
            }
            $this->tokens[] = $token;
        }
        if ($hasComment) {
            throw $this->failure('禁止在语句内部夹带注释绕写');
        }
    }

    public function parse(): void
    {
        if ($this->takeWords('create')) {
            $this->parseCreate();
        } elseif ($this->takeWords('alter', 'table')) {
            $this->parseAlterTable();
        } elseif ($this->takeWords('drop', 'table')) {
            $this->context = 'DROP TABLE';
            do {
                $this->takeTable();
            } while ($this->takeSymbol(','));
        } elseif ($this->takeWords('drop', 'index')) {
            $this->parseDropIndex();
        } elseif ($this->isPostgres() && $this->takeWords('comment', 'on')) {
            $this->parseComment();
        } else {
            throw $this->unexpected();
        }
        if ($this->cursor < count($this->tokens)) {
            throw $this->unexpected();
        }
    }

    private function parseCreate(): void
    {
        $isUnique = $this->takeWords('unique');
        if ($this->takeWords('index')) {
            $this->parseCreateIndex();

            return;
        }
        if ($isUnique) {
            throw $this->unexpected();
        }
        if ($this->isPostgres()) {
            $this->takeWords('unlogged');
        }
        $this->expectWords('table');
        $this->context = 'CREATE TABLE';
        $this->takeTable();
        $this->expectSymbol('(');
        do {
            if (!$this->parseTableConstraint()) {
                $this->parseColumn();
            }
        } while ($this->takeSymbol(','));
        $this->expectSymbol(')');
        if (!$this->isPostgres()) {
            $this->parseTableOptions();
        }
    }

    private function parseTableOptions(): void
    {
        while ($this->cursor < count($this->tokens)) {
            if ($this->takeWords('engine')) {
                $this->takeSymbol('=');
                $this->expectWords('innodb');
            } elseif ($this->takeWords('comment')) {
                $this->takeSymbol('=');
                $this->expectKind(SqlToken::STRING);
            } elseif ($this->takeWords('auto_increment')) {
                $this->takeSymbol('=');
                $this->expectKind(SqlToken::NUMBER);
            } else {
                $isDefault = $this->takeWords('default');
                if (!$this->parseCharset(true) && ($isDefault || !$this->parseRowFormat())) {
                    throw $this->unexpected();
                }
            }
            $this->takeSymbol(',');
        }
    }

    private function parseRowFormat(): bool
    {
        if (!$this->takeWords('row_format')) {
            return false;
        }
        $this->takeSymbol('=');
        $this->expectOneOf(['default', 'dynamic', 'compact', 'compressed', 'redundant']);

        return true;
    }

    private function parseCharset(bool $allowEquals): bool
    {
        if (!$this->takeWords('character', 'set') && !$this->takeWords('charset') && !$this->takeWords('collate')) {
            return false;
        }
        if ($allowEquals) {
            $this->takeSymbol('=');
        }
        $this->expectKind(SqlToken::WORD);

        return true;
    }

    private function parseColumn(): void
    {
        $this->takeIdentifier();
        $this->parseType();
        while ($this->parseColumnOption()) {
            continue;
        }
    }

    private function parseColumnOption(): bool
    {
        if ($this->takeWords('constraint')) {
            $this->takeIdentifier();
        }
        if ($this->takeWords('not', 'null') || $this->takeWords('null')
            || $this->takeWords('primary', 'key') || $this->parseDeferrable()) {
            return true;
        }
        if ($this->takeWords('unique')) {
            if (!$this->isPostgres()) {
                $this->takeWords('key');
            }

            return true;
        }
        if ($this->takeWords('default')) {
            $this->parseDefault();

            return true;
        }
        if ($this->takeWords('check')) {
            $this->parseParenthesized();

            return true;
        }
        if ($this->takeWords('references')) {
            $this->parseReference();

            return true;
        }
        if ($this->takeWords('generated')) {
            $this->parseGenerated();

            return true;
        }

        return $this->isPostgres() ? $this->parseCollation() : $this->parseMysqlOption();
    }

    private function parseMysqlOption(): bool
    {
        if ($this->takeWords('auto_increment') || $this->takeWords('visible') || $this->takeWords('invisible')) {
            return true;
        }
        if ($this->takeWords('comment')) {
            $this->expectKind(SqlToken::STRING);

            return true;
        }
        if ($this->takeWords('on', 'update')) {
            $this->expectOneOf(['current_timestamp']);
            $this->parsePrecision();

            return true;
        }
        if ($this->takeWords('as')) {
            $this->parseMysqlGenerated();

            return true;
        }

        return $this->parseCharset(false);
    }

    private function parseGenerated(): void
    {
        $isAlways = $this->takeWords('always');
        if (!$isAlways) {
            if (!$this->isPostgres()) {
                throw $this->unexpected();
            }
            $this->expectWords('by', 'default');
        }
        $this->expectWords('as');
        if (!$this->isPostgres()) {
            $this->parseMysqlGenerated();

            return;
        }
        if ($isAlways && !$this->peek()?->isWord('identity')) {
            $this->parseParenthesized();
            $this->expectWords('stored');

            return;
        }
        $this->expectWords('identity');
        $this->parseIdentityOptions();
    }

    private function parseMysqlGenerated(): void
    {
        $this->parseParenthesized();
        if (!$this->takeWords('stored')) {
            $this->takeWords('virtual');
        }
    }

    /** SEQUENCE NAME 会把自增序列放到别处，只接受数值类选项。 */
    private function parseIdentityOptions(): void
    {
        if (!$this->takeSymbol('(')) {
            return;
        }
        while (!$this->takeSymbol(')')) {
            if ($this->takeWords('no')) {
                $this->expectOneOf(['minvalue', 'maxvalue', 'cycle']);
                continue;
            }
            if ($this->takeWords('cycle')) {
                continue;
            }
            if ($this->takeWords('start')) {
                $this->takeWords('with');
            } elseif ($this->takeWords('increment')) {
                $this->takeWords('by');
            } else {
                $this->expectOneOf(['minvalue', 'maxvalue', 'cache']);
            }
            $this->takeSymbol('-');
            $this->expectKind(SqlToken::NUMBER);
        }
    }

    private function parseType(): void
    {
        $type = $this->expectOneOf($this->isPostgres()
            ? [...self::POSTGRES_TYPES, 'double']
            : self::MYSQL_TYPES);
        if ($type === 'double') {
            if (!$this->takeWords('precision') && $this->isPostgres()) {
                throw $this->unexpected();
            }
        } elseif ($type === 'character') {
            $this->takeWords('varying');
        } elseif ($type === 'enum' || $type === 'set') {
            $this->expectSymbol('(');
            do {
                $this->expectKind(SqlToken::STRING);
            } while ($this->takeSymbol(','));
            $this->expectSymbol(')');

            return;
        }
        $this->parsePrecision();
        if (!$this->isPostgres()) {
            if (!$this->takeWords('unsigned')) {
                $this->takeWords('integer');
            }

            return;
        }
        if ($type === 'time' || $type === 'timestamp') {
            if ($this->takeWords('with') || $this->takeWords('without')) {
                $this->expectWords('time', 'zone');
            }
        }
        while ($this->takeSymbol('[')) {
            $this->expectSymbol(']');
        }
    }

    private function parsePrecision(): void
    {
        if (!$this->takeSymbol('(')) {
            return;
        }
        if (!$this->takeSymbol(')')) {
            do {
                $this->expectKind(SqlToken::NUMBER);
            } while ($this->takeSymbol(','));
            $this->expectSymbol(')');
        }
    }

    private function parseCollation(): bool
    {
        if (!$this->takeWords('collate')) {
            return false;
        }
        $token = $this->next();
        if ($token->kind !== SqlToken::QUOTED
            || preg_match('/^"(?:C|POSIX|ucs_basic|default|[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]+)*-x-icu)"$/', $token->text) !== 1) {
            throw $this->failure('使用了未审定的排序规则');
        }

        return true;
    }

    private function parseDeferrable(): bool
    {
        return $this->isPostgres() && ($this->takeWords('not', 'deferrable') || $this->takeWords('deferrable')
            || $this->takeWords('initially', 'deferred') || $this->takeWords('initially', 'immediate'));
    }

    private function parseTableConstraint(): bool
    {
        $isNamed = $this->takeWords('constraint');
        if ($isNamed) {
            $this->takeIdentifier();
        }
        if ($this->takeWords('primary', 'key')) {
            $this->parseColumnList();
        } elseif ($this->takeWords('unique')) {
            if (!$this->isPostgres() && ($this->takeWords('key') || $this->takeWords('index'))) {
                $this->takeIndex();
                $this->parseIndexKeys();

                return true;
            }
            $this->parseColumnList();
        } elseif ($this->takeWords('foreign', 'key')) {
            $this->parseColumnList();
            $this->expectWords('references');
            $this->parseReference();
        } elseif ($this->takeWords('check')) {
            $this->parseParenthesized();
        } elseif (!$isNamed && !$this->isPostgres() && ($this->takeWords('key') || $this->takeWords('index'))) {
            $this->takeIndex();
            $this->parseIndexKeys();

            return true;
        } elseif ($isNamed) {
            throw $this->unexpected();
        } else {
            return false;
        }
        while ($this->parseDeferrable()) {
            continue;
        }
        if ($this->isPostgres() && $this->context === 'ALTER TABLE') {
            $this->takeWords('not', 'valid');
        }

        return true;
    }

    private function parseReference(): void
    {
        $context = $this->context;
        $this->context = 'FOREIGN KEY REFERENCES';
        $this->takeTable();
        $this->context = $context;
        if ($this->peek()?->isSymbol('(') === true) {
            $this->parseColumnList();
        }
        if ($this->takeWords('match')) {
            $this->expectOneOf(['simple', 'full']);
        }
        while ($this->takeWords('on', 'delete') || $this->takeWords('on', 'update')) {
            if ($this->takeWords('no', 'action') || $this->takeWords('restrict')) {
                continue;
            }
            $this->expectWords('set');
            $this->expectOneOf(['null', 'default']);
        }
    }

    private function parseColumnList(): void
    {
        $this->expectSymbol('(');
        do {
            $this->takeIdentifier();
        } while ($this->takeSymbol(','));
        $this->expectSymbol(')');
    }

    private function parseAlterTable(): void
    {
        $this->context = 'ALTER TABLE';
        if ($this->isPostgres()) {
            $this->takeWords('only');
        }
        $this->takeTable();
        do {
            $this->parseAlterAction();
        } while ($this->takeSymbol(','));
    }

    private function parseAlterAction(): void
    {
        if ($this->takeWords('add')) {
            if ($this->takeWords('column')) {
                $this->parseColumn();
                $this->parsePosition();
            } elseif (!$this->parseTableConstraint()) {
                throw $this->unexpected();
            }
        } elseif ($this->takeWords('drop')) {
            $this->parseDropAction();
        } elseif ($this->takeWords('alter', 'column')) {
            $this->takeIdentifier();
            $this->parseColumnChange();
        } elseif (!$this->isPostgres() && $this->takeWords('modify', 'column')) {
            $this->parseColumn();
            $this->parsePosition();
        } elseif (!$this->isPostgres() && $this->takeWords('change', 'column')) {
            $column = $this->takeIdentifier();
            $next = $this->peek();
            if ($next === null || $this->identifierName($next) !== $column) {
                throw $this->failure('禁止借 CHANGE COLUMN 重命名列');
            }
            $this->parseColumn();
            $this->parsePosition();
        } else {
            throw $this->unexpected();
        }
    }

    private function parseDropAction(): void
    {
        if ($this->takeWords('column') || $this->takeWords('constraint')) {
            $this->takeIdentifier();

            return;
        }
        if ($this->isPostgres()) {
            throw $this->unexpected();
        }
        if ($this->takeWords('primary', 'key')) {
            return;
        }
        if (!$this->takeWords('index')) {
            $this->expectWords('key');
        }
        $this->takeIndex();
    }

    private function parseColumnChange(): void
    {
        if ($this->takeWords('set', 'default')) {
            $this->parseDefault();

            return;
        }
        if ($this->takeWords('drop', 'default')) {
            return;
        }
        if (!$this->isPostgres()) {
            throw $this->unexpected();
        }
        if ($this->takeWords('set', 'not', 'null') || $this->takeWords('drop', 'not', 'null')
            || $this->takeWords('drop', 'identity')) {
            return;
        }
        if ($this->takeWords('add', 'generated')) {
            $this->parseGenerated();

            return;
        }
        $this->takeWords('set', 'data');
        $this->expectWords('type');
        $this->parseType();
        $this->parseCollation();
        if ($this->takeWords('using')) {
            $this->parseExpression(false);
        }
    }

    private function parsePosition(): void
    {
        if (!$this->isPostgres() && !$this->takeWords('first') && $this->takeWords('after')) {
            $this->takeIdentifier();
        }
    }

    private function parseCreateIndex(): void
    {
        $this->context = 'CREATE INDEX';
        $this->takeIndex();
        $this->expectWords('on');
        if ($this->isPostgres()) {
            $this->takeWords('only');
        }
        $this->takeTable();
        if ($this->isPostgres() && $this->takeWords('using')) {
            $this->expectOneOf(['btree', 'hash', 'gin', 'gist', 'brin', 'spgist']);
        }
        $this->parseIndexKeys();
        if (!$this->isPostgres()) {
            return;
        }
        if ($this->takeWords('include')) {
            $this->parseColumnList();
        }
        if ($this->takeWords('nulls')) {
            $this->takeWords('not');
            $this->expectWords('distinct');
        }
        if ($this->takeWords('with')) {
            $this->expectSymbol('(');
            $this->expectWords('fillfactor');
            $this->expectSymbol('=');
            $this->expectKind(SqlToken::NUMBER);
            $this->expectSymbol(')');
        }
        if ($this->takeWords('where')) {
            $this->parseExpression(true);
        }
    }

    private function parseIndexKeys(): void
    {
        $this->expectSymbol('(');
        do {
            if ($this->peek()?->isSymbol('(') === true) {
                $this->parseParenthesized();
            } elseif ($this->peek(1)?->isSymbol('(') === true && $this->peek(2)?->kind !== SqlToken::NUMBER) {
                $this->parseFunction();
            } else {
                $this->takeIdentifier();
                $this->parsePrecision();
            }
            if ($this->isPostgres()) {
                $this->parseCollation();
                $class = $this->peek();
                if ($class !== null && in_array(strtolower($class->text), self::OPERATOR_CLASSES, true)) {
                    ++$this->cursor;
                }
            }
            if (!$this->takeWords('asc')) {
                $this->takeWords('desc');
            }
            if ($this->isPostgres() && $this->takeWords('nulls')) {
                $this->expectOneOf(['first', 'last']);
            }
        } while ($this->takeSymbol(','));
        $this->expectSymbol(')');
        if ($this->isPostgres()) {
            return;
        }
        if ($this->takeWords('using')) {
            $this->expectOneOf(['btree', 'hash']);
        }
        if ($this->takeWords('comment')) {
            $this->expectKind(SqlToken::STRING);
        }
    }

    private function parseDropIndex(): void
    {
        $this->context = 'DROP INDEX';
        do {
            $this->takeIndex();
        } while ($this->isPostgres() && $this->takeSymbol(','));
        if (!$this->isPostgres()) {
            $this->expectWords('on');
            $this->takeTable();
        }
    }

    private function parseComment(): void
    {
        $kind = $this->expectOneOf(['table', 'column', 'index']);
        $this->context = 'COMMENT ON ' . strtoupper($kind);
        if ($kind === 'index') {
            $this->takeIndex();
        } else {
            $this->takeTable($kind === 'column');
        }
        if ($kind === 'column') {
            $this->expectSymbol('.');
            $this->takeIdentifier();
        }
        $this->expectWords('is');
        if (!$this->takeWords('null')) {
            $this->expectKind(SqlToken::STRING);
        }
    }

    private function parseDefault(): void
    {
        $token = $this->peek();
        if ($token === null) {
            throw $this->unexpected();
        }
        if ($token->isSymbol('(')) {
            $this->parseParenthesized();
        } elseif ($token->kind === SqlToken::WORD && $this->peek(1)?->isSymbol('(') === true) {
            $this->parseFunction();
        } elseif ($token->kind === SqlToken::WORD) {
            $this->expectOneOf(['null', 'true', 'false', ...self::TIME_KEYWORDS]);
        } elseif ($token->kind === SqlToken::STRING) {
            ++$this->cursor;
        } else {
            if (!$this->takeSymbol('-')) {
                $this->takeSymbol('+');
            }
            $this->expectKind(SqlToken::NUMBER);
        }
        $this->parseCasts();
    }

    private function parseCasts(): void
    {
        while ($this->isPostgres() && $this->takeSymbol(':')) {
            $this->expectSymbol(':');
            $this->parseType();
        }
    }

    private function parseParenthesized(): void
    {
        $this->expectSymbol('(');
        $this->parseExpression(true);
        $this->expectSymbol(')');
    }

    private function parseFunction(): void
    {
        $name = $this->next();
        $allowed = [...self::SHARED_FUNCTIONS, ...self::TIME_KEYWORDS,
            ...($this->isPostgres() ? self::POSTGRES_FUNCTIONS : self::MYSQL_FUNCTIONS)];
        $isCast = $name->isWord('cast');
        if ($name->kind !== SqlToken::WORD || (!$isCast && !in_array(strtolower($name->text), $allowed, true))) {
            throw $this->failure('调用了未审定的函数 ' . $name->text);
        }
        $this->expectSymbol('(');
        if (!$isCast && $this->takeSymbol(')')) {
            return;
        }
        $this->parseExpression(true);
        if ($isCast) {
            $this->expectWords('as');
            $this->parseType();
        }
        $this->expectSymbol(')');
    }

    /**
     * 逐词核对表达式，停在与起点同层的右括号、AS 或语句结尾。
     * 裸标识符只能是本表的列；isNested 为假时同层逗号也视为结束。
     */
    private function parseExpression(bool $isNested): void
    {
        $start = $this->cursor;
        while (($token = $this->peek()) !== null) {
            if ($token->isSymbol(')') || $token->isWord('as') || (!$isNested && $token->isSymbol(','))) {
                break;
            }
            if ($token->isSymbol('(')) {
                $this->parseParenthesized();
            } elseif ($token->kind === SqlToken::SYMBOL) {
                $this->parseOperator($token);
            } elseif ($token->kind === SqlToken::WORD || $token->kind === SqlToken::QUOTED) {
                $this->parseExpressionWord($token);
            } else {
                ++$this->cursor;
            }
        }
        if ($this->cursor === $start) {
            throw $this->unexpected();
        }
    }

    private function parseOperator(SqlToken $token): void
    {
        if ($token->text === ':') {
            if (!$this->isPostgres()) {
                throw $this->unexpected();
            }
            $this->parseCasts();

            return;
        }
        $allowed = $this->isPostgres() ? '=<>!+-*/%|~,[]@?#' : '=<>!+-*/%|,';
        if (!str_contains($allowed, $token->text)) {
            throw $this->unexpected();
        }
        ++$this->cursor;
    }

    private function parseExpressionWord(SqlToken $token): void
    {
        $word = strtolower($token->text);
        $isKeyword = $token->kind === SqlToken::WORD && in_array($word, self::EXPRESSION_KEYWORDS, true);
        if ($isKeyword) {
            ++$this->cursor;

            return;
        }
        $next = $this->peek(1);
        if ($next?->isSymbol('(') === true) {
            $this->parseFunction();

            return;
        }
        // 「类型名 字面量」写法会触发任意类型的输入函数，例如 regclass
        if ($next?->kind === SqlToken::STRING) {
            throw $this->unexpected();
        }
        if ($token->kind === SqlToken::WORD && in_array($word, self::BLOCKED_KEYWORDS, true)) {
            throw $this->unexpected();
        }
        if ($token->kind === SqlToken::WORD && in_array($word, self::TIME_KEYWORDS, true)) {
            ++$this->cursor;

            return;
        }
        $this->takeIdentifier();
    }

    private function takeTable(bool $allowColumn = false): void
    {
        $name = $this->takeObjectName('表', $allowColumn);
        if (!$this->scope->allowsTableName($name)) {
            throw $this->failure("越界访问非所属表 {$name}（允许前缀：{$this->scope->allowedTablePrefix}）");
        }
        $this->assertRegistered('table', $name);
    }

    private function takeIndex(): void
    {
        $name = $this->takeObjectName('索引', false);
        if (str_contains($name, MigrationOwnershipScope::HOST_TABLE_PREFIX)) {
            throw $this->failure("索引名 {$name} 禁止包含宿主前缀");
        }
        if (!str_contains($name, $this->scope->allowedTablePrefix)) {
            throw $this->failure("索引名 {$name} 必须包含本插件前缀 {$this->scope->allowedTablePrefix}");
        }
        $this->assertRegistered('index', $name);
    }

    private function takeObjectName(string $label, bool $allowColumn): string
    {
        $name = $this->takeIdentifier();
        if (!$allowColumn && $this->peek()?->isSymbol('.') === true) {
            throw $this->failure("禁止用 schema 或库名限定{$label} {$name}");
        }

        return $name;
    }

    /** @param 'table'|'index' $objectType */
    private function assertRegistered(string $objectType, string $name): void
    {
        if (!$this->scope->ownsRegisteredObject($objectType, $name)) {
            throw $this->failure(($objectType === 'table' ? '目标表 ' : '目标索引 ') . $name . ' 未登记为本插件所有');
        }
        $this->targetVerifier?->assertTarget($objectType, $name, $this->context);
    }

    private function takeIdentifier(): string
    {
        $name = $this->identifierName($this->next());
        if ($name === null) {
            --$this->cursor;
            throw $this->unexpected();
        }

        return $name;
    }

    /** 名称须为小写蛇形；只有 PostgreSQL 的裸标识符会被服务器折叠成小写。 */
    private function identifierName(SqlToken $token): ?string
    {
        if ($token->kind === SqlToken::QUOTED) {
            $name = substr($token->text, 1, -1);
        } elseif ($token->kind === SqlToken::WORD) {
            $name = $this->isPostgres() ? strtolower($token->text) : $token->text;
        } else {
            return null;
        }

        return preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name) === 1 ? $name : null;
    }

    private function peek(int $ahead = 0): ?SqlToken
    {
        return $this->tokens[$this->cursor + $ahead] ?? null;
    }

    private function next(): SqlToken
    {
        $token = $this->peek();
        if ($token === null) {
            throw $this->unexpected();
        }
        ++$this->cursor;

        return $token;
    }

    private function takeWords(string ...$words): bool
    {
        foreach (array_values($words) as $index => $word) {
            if ($this->peek($index)?->isWord($word) !== true) {
                return false;
            }
        }
        $this->cursor += count($words);

        return true;
    }

    private function expectWords(string ...$words): void
    {
        if (!$this->takeWords(...$words)) {
            throw $this->unexpected();
        }
    }

    /** @param list<string> $words */
    private function expectOneOf(array $words): string
    {
        $token = $this->peek();
        $word = $token?->kind === SqlToken::WORD ? strtolower($token->text) : '';
        if (!in_array($word, $words, true)) {
            throw $this->unexpected();
        }
        ++$this->cursor;

        return $word;
    }

    private function takeSymbol(string $symbol): bool
    {
        if ($this->peek()?->isSymbol($symbol) !== true) {
            return false;
        }
        ++$this->cursor;

        return true;
    }

    private function expectSymbol(string $symbol): void
    {
        if (!$this->takeSymbol($symbol)) {
            throw $this->unexpected();
        }
    }

    private function expectKind(string $kind): void
    {
        if ($this->peek()?->kind !== $kind) {
            throw $this->unexpected();
        }
        ++$this->cursor;
    }

    private function isPostgres(): bool
    {
        return $this->dialect === MigrationDialect::Postgres;
    }

    private function unexpected(): MigrationException
    {
        $token = $this->peek();

        return $this->failure($token === null
            ? '语句不完整，无法完整解析'
            : '包含禁止或无法可靠解析的内容：' . mb_substr($token->text, 0, 64));
    }

    private function failure(string $reason): MigrationException
    {
        $subject = $this->context === '' ? '迁移 SQL ' : "的 {$this->context} ";

        return new MigrationException("插件 {$this->scope->namespace} {$subject}{$reason}");
    }
}
