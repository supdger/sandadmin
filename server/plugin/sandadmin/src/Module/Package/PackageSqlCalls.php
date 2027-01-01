<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件迁移表达式的函数白名单。
 * 加列、加约束会对已有数据逐行求值，函数的副作用不随事务回滚，
 * 所以左括号前只认得已登记的关键字、类型、函数，或紧跟建表类关键字的对象名。
 */
final class PackageSqlCalls
{
    /** 可以直接跟左括号的语法关键字与索引方法。 */
    private const KEYWORDS = [
        'add', 'all', 'and', 'any', 'as', 'between', 'both', 'brin', 'btree', 'by', 'case', 'check', 'column', 'columns',
        'default', 'else', 'for', 'from', 'gin', 'gist', 'hash', 'hnsw', 'identity', 'ilike', 'in', 'include', 'index',
        'ivfflat', 'key', 'leading', 'like', 'list', 'not', 'null', 'or', 'range', 'row', 'set', 'some', 'spgist', 'than',
        'then', 'trailing', 'unique', 'values', 'when', 'where', 'with',
    ];

    private const TYPES = [
        'bigint', 'binary', 'bit', 'blob', 'bpchar', 'char', 'character', 'datetime', 'dec', 'decimal', 'double', 'enum',
        'float', 'halfvec', 'int', 'integer', 'interval', 'mediumint', 'numeric', 'real', 'second', 'smallint',
        'sparsevec', 'text', 'time', 'timestamp', 'timestamptz', 'timetz', 'tinyint', 'varbinary', 'varbit', 'varchar',
        'varying', 'vector', 'year',
    ];

    /** 两种数据库都没有副作用、也不会把参数当 SQL 执行的内置函数。 */
    private const FUNCTIONS = [
        'abs', 'cast', 'ceil', 'ceiling', 'char_length', 'character_length', 'coalesce', 'concat', 'concat_ws',
        'current_date', 'current_time', 'current_timestamp', 'extract', 'floor', 'greatest', 'least', 'left', 'length',
        'localtime', 'localtimestamp', 'lower', 'ltrim', 'md5', 'mod', 'now', 'nullif', 'octet_length', 'position',
        'replace', 'reverse', 'right', 'round', 'rtrim', 'sign', 'substring', 'trim', 'upper',
    ];

    /** nextval 与 currval 的目标序列另由归属校验把关。 */
    private const PGSQL_FUNCTIONS = [
        'array_length', 'btrim', 'cardinality', 'clock_timestamp', 'currval', 'date_part', 'date_trunc',
        'gen_random_uuid', 'json_array_length', 'json_build_array', 'json_build_object', 'json_typeof',
        'jsonb_array_length', 'jsonb_build_array', 'jsonb_build_object', 'jsonb_typeof', 'nextval', 'num_nonnulls',
        'num_nulls', 'starts_with', 'statement_timestamp', 'to_tsvector', 'transaction_timestamp',
    ];

    private const MYSQL_FUNCTIONS = [
        'bin_to_uuid', 'convert', 'date', 'day', 'if', 'ifnull', 'json_array', 'json_contains', 'json_extract',
        'json_length', 'json_object', 'json_type', 'json_unquote', 'json_valid', 'month', 'regexp_like', 'sha2',
        'unix_timestamp', 'uuid', 'uuid_to_bin',
    ];

    /** @param string $scanLine PackageSqlText::maskStrings() 处理过的单条语句 */
    public static function problem(string $scanLine, string $dialect): ?string
    {
        $pattern = '/"(?:[^"]|"")*"|`(?:[^`]|``)*`|\'[^\']*\'|[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*|[0-9][A-Za-z0-9_$.\x80-\xff]*|\S/';
        if (preg_match_all($pattern, $scanLine, $matches) === false) {
            return 'expression is not fully parseable';
        }
        $tokens = $matches[0];
        $allowed = array_fill_keys(array_merge(
            self::KEYWORDS,
            self::TYPES,
            self::FUNCTIONS,
            $dialect === 'mysql' ? self::MYSQL_FUNCTIONS : self::PGSQL_FUNCTIONS,
        ), true);
        // 只有这些未加引号的关键字后面才允许出现「对象名 + 左括号」
        $holders = $dialect === 'mysql'
            ? ['table', 'references', 'on', 'index', 'key', 'unique']
            : ['table', 'references', 'on', 'only'];
        $columnComment = $dialect === 'pgsql'
            && strtoupper(implode(' ', array_slice($tokens, 0, 3))) === 'COMMENT ON COLUMN';
        // MySQL 索引列清单里允许 name(16) 这类前缀长度写法：key/index/unique/on
        // 引出的左括号是列清单，清单内层紧跟纯数字的圆括号按前缀长度而不是函数看
        $depth = 0;
        $indexLists = [];
        foreach ($tokens as $index => $token) {
            if ($token === '(') {
                $name = $tokens[$index - 1] ?? '';
                $isWord = $index > 0 && preg_match('/^[A-Za-z0-9_"`\x80-\xff]/', $name) === 1;
                $indexColumnGroup = false;
                if ($isWord) {
                    $before = strtolower($tokens[$index - 2] ?? '');
                    $known = isset($allowed[strtolower($name)]);
                    if ($before === '.') {
                        // 能走到这里的点号前面只可能是 pg_catalog，函数名仍须在白名单
                        $known = $known && $dialect === 'pgsql';
                    } elseif (!$known) {
                        $known = in_array($before, $holders, true) && !ctype_digit($name[0]);
                        $indexColumnGroup = $known && in_array($before, ['index', 'key', 'unique', 'on'], true);
                    }
                    if (!$known && $dialect === 'mysql' && in_array($depth, $indexLists, true)) {
                        $length = $tokens[$index + 1] ?? '';
                        if (ctype_digit($length) && ($tokens[$index + 2] ?? '') === ')') {
                            $known = true;
                        }
                    }
                    if (!$known) {
                        return 'function or type is not in the allowlist: ' . $name;
                    }
                }
                $depth++;
                if ($indexColumnGroup) {
                    $indexLists[] = $depth;
                }
                continue;
            }
            if ($token === ')') {
                $indexLists = array_values(array_filter(
                    $indexLists,
                    static fn (int $listDepth): bool => $listDepth < $depth,
                ));
                $depth = max(0, $depth - 1);
                continue;
            }
            // 点号可以跨库取表，PostgreSQL 还能用 (值).函数 的写法调用函数
            if ($token === '.') {
                $catalogCall = $dialect === 'pgsql'
                    && strtolower($tokens[$index - 1] ?? '') === 'pg_catalog'
                    && ($tokens[$index + 2] ?? '') === '(';
                if (!$catalogCall && !($columnComment && $index === 4)) {
                    return 'qualified name is not allowed';
                }
            }
        }

        return null;
    }
}
