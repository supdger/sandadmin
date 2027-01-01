<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件迁移 SQL 的字面量与注释边界。
 * 拆句、掩码和数据库对边界的判断必须一致：凡是 PostgreSQL 与 MySQL 理解不同、
 * 或需要额外转义规则才能读懂的写法一律拒绝，不去猜数据库会怎么断句。
 */
final class PackageSqlText
{
    /** 返回首个边界有歧义的写法；null 表示各处扫描结果与数据库一致。 */
    public static function boundaryProblem(string $sql, string $dialect): ?string
    {
        // 控制字符会改变注释与空白的认定，字符串之外只接受普通空白
        $control = '/[\x00-\x08\x0e-\x1f\x7f]/';
        $postgres = $dialect === 'pgsql';
        $length = strlen($sql);
        $offset = 0;
        while ($offset < $length) {
            $char = $sql[$offset];
            $next = $sql[$offset + 1] ?? '';
            if ($char === "'" || $char === '"' || $char === '`') {
                if ($char === '`' && $postgres) {
                    return 'backtick outside mysql';
                }
                // E''、U&''、N''、_utf8mb4'' 等前缀会改变引号内的转义规则
                if ($char !== '`' && $offset > 0 && preg_match('/[A-Za-z0-9_$&\x80-\xff]/', $sql[$offset - 1]) === 1) {
                    return 'prefixed string literal';
                }
                $end = self::literalEnd($sql, $offset);
                if ($end === null) {
                    return 'ambiguous or unterminated string literal';
                }
                $offset = $end;
                continue;
            }
            if (preg_match($control, $char) === 1) {
                return 'control character outside string literal';
            }
            if (preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*+/', $sql, $word, 0, $offset) === 1) {
                $offset += strlen($word[0]);
                continue;
            }
            if (preg_match('/\G[0-9][0-9.]*+(?:[eE][+-]?[0-9]++)?/', $sql, $number, 0, $offset) === 1) {
                $offset += strlen($number[0]);
                // 1e1TABLE 这类写法会被数据库切成数字加关键字，词边界匹配看不见
                if (preg_match('/\G[A-Za-z_$\x80-\xff]/', $sql, $match, 0, $offset) === 1) {
                    return 'number joined with a word';
                }
                continue;
            }
            if ($postgres && $char === '$' && preg_match('/\G\$(?:[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)?\$/', $sql, $match, 0, $offset) === 1) {
                return 'dollar quoted literal';
            }
            if ($char === '#' && $postgres) {
                return 'hash outside mysql comment';
            }
            if ($char === '-' && $next === '-') {
                $after = $sql[$offset + 2] ?? '';
                if ($after !== '' && !ctype_space($after)) {
                    if ($postgres) {
                        return 'dash comment misses following space';
                    }
                    $offset += 2;
                    continue;
                }
            }
            if ($char === '#' || ($char === '-' && $next === '-')) {
                $newline = strpos($sql, "\n", $offset);
                $end = $newline === false ? $length : $newline;
                if (preg_match($control, substr($sql, $offset, $end - $offset)) === 1) {
                    return 'control character outside string literal';
                }
                // PostgreSQL 把单独的回车也当行尾，之后的内容会被执行
                if ($postgres && str_contains(rtrim(substr($sql, $offset, $end - $offset), "\r"), "\r")) {
                    return 'carriage return inside line comment';
                }
                $offset = $end;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $offset + 2);
                if ($end === false) {
                    return 'unterminated block comment';
                }
                $body = substr($sql, $offset + 2, $end - $offset - 2);
                if (preg_match('/^(?:!|M!|\+)/i', $body) === 1) {
                    return 'executable mysql comment';
                }
                if (preg_match($control, $body) === 1) {
                    return 'control character outside string literal';
                }
                if (str_contains($body, '/*')) {
                    return 'nested block comment';
                }
                $offset = $end + 2;
                continue;
            }
            ++$offset;
        }

        return null;
    }

    /**
     * 抹掉字符串内容并保持字节偏移不变；引号包裹的标识符原样保留。
     * 只能用于 boundaryProblem() 已放行的 SQL。
     */
    public static function maskStrings(string $sql, string $dialect): string
    {
        $result = '';
        $length = strlen($sql);
        $offset = 0;
        while ($offset < $length) {
            $char = $sql[$offset];
            if ($char !== "'" && $char !== '"' && $char !== '`') {
                $result .= $char;
                ++$offset;
                continue;
            }
            $end = self::literalEnd($sql, $offset) ?? $length;
            $literal = substr($sql, $offset, $end - $offset);
            $masked = $char === "'" || ($char === '"' && $dialect === 'mysql');
            $result .= $masked ? $char . str_repeat(' ', max(0, strlen($literal) - 2)) . $char : $literal;
            $offset = $end;
        }

        return $result;
    }

    /** 返回收尾引号之后的偏移；反斜杠紧挨引号时两种数据库断句不同，按无法判断处理。 */
    private static function literalEnd(string $sql, int $start): ?int
    {
        $quote = $sql[$start];
        $length = strlen($sql);
        $offset = $start + 1;
        while ($offset < $length) {
            $char = $sql[$offset];
            $next = $sql[$offset + 1] ?? '';
            if ($char === '\\' && $quote !== '`') {
                if ($next === "'" || $next === '"') {
                    return null;
                }
                $offset += $next === '\\' ? 2 : 1;
                continue;
            }
            if ($char !== $quote) {
                ++$offset;
                continue;
            }
            if ($next !== $quote) {
                return $offset + 1;
            }
            $offset += 2;
        }

        return null;
    }
}
