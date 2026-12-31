<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 迁移文件的方言语句拆分器：逐条执行的边界必须与目标数据库词法一致。
 * PostgreSQL 普通字符串按 standard_conforming_strings=on 解析，执行器在同一受控会话固定该设置。
 * 无法完整识别字符串、标识符、注释或 dollar-quoted string 时直接拒绝，避免
 * 校验器与执行器对同一份 SQL 得出不同语句边界。
 *
 * @phpstan-type SqlToken array{kind: string, text: string, raw: string}
 */
final class SqlStatementSplitter
{
    /**
     * MySQL 只认 `/*!` 这一个可执行注释入口；迁移 SQL 失败关闭，入口字节出现在
     * 普通文本或字符串里同样拒绝，避免引号 sql_mode 差异造成校验与执行不一致。
     */
    public static function hasExecutableCommentSyntax(string $sql): bool
    {
        return str_contains($sql, '/*!');
    }

    /**
     * @return list<string> 去掉头尾空白的非空语句，顺序与原文件一致；注释并入所属语句
     */
    public static function split(string $sql, MigrationDialect $dialect): array
    {
        $statements = [];
        $buffer = '';
        $hasStatement = false;
        foreach (self::lex($sql, $dialect) as $token) {
            if ($token['kind'] === 'symbol' && $token['raw'] === ';') {
                if ($hasStatement) {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                $hasStatement = false;
                continue;
            }
            if ($token['kind'] !== 'whitespace' && $token['kind'] !== 'comment') {
                $hasStatement = true;
            }
            $buffer .= $token['raw'];
        }
        if ($hasStatement) {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /**
     * 返回覆盖输入全部字节的最小词法单元。text 是供校验使用的逻辑内容，
     * raw 是必须原样保留的输入字节。
     *
     * @return list<SqlToken>
     */
    public static function lex(string $sql, MigrationDialect $dialect): array
    {
        $tokens = [];
        $length = strlen($sql);
        $offset = 0;
        while ($offset < $length) {
            $char = $sql[$offset];
            $next = $offset + 1 < $length ? $sql[$offset + 1] : '';
            if (ctype_space($char)) {
                $end = $offset + 1;
                while ($end < $length && ctype_space($sql[$end])) {
                    ++$end;
                }
                $tokens[] = self::token('whitespace', substr($sql, $offset, $end - $offset));
                $offset = $end;
                continue;
            }
            if (($dialect === MigrationDialect::Postgres && $char === '-' && $next === '-')
                || ($dialect === MigrationDialect::Mysql && ($char === '#' || self::isMysqlDashComment($sql, $offset)))) {
                $end = self::lineCommentEnd($sql, $offset, $dialect);
                $tokens[] = self::token('comment', substr($sql, $offset, $end - $offset));
                $offset = $end;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = self::blockCommentEnd($sql, $offset, $dialect === MigrationDialect::Postgres);
                $tokens[] = self::token('comment', substr($sql, $offset, $end - $offset));
                $offset = $end;
                continue;
            }
            if ($dialect === MigrationDialect::Postgres && in_array($char, ['e', 'E'], true) && $next === "'") {
                $quoted = self::quotedToken($sql, $offset + 1, "'", true, 'string', $offset);
                $tokens[] = $quoted['token'];
                $offset = $quoted['next'];
                continue;
            }
            if ($char === "'") {
                $quoted = self::quotedToken(
                    $sql,
                    $offset,
                    "'",
                    $dialect === MigrationDialect::Mysql,
                    'string',
                    $offset,
                );
                $tokens[] = $quoted['token'];
                $offset = $quoted['next'];
                continue;
            }
            if ($char === '"') {
                $quoted = self::quotedToken(
                    $sql,
                    $offset,
                    '"',
                    $dialect === MigrationDialect::Mysql,
                    $dialect === MigrationDialect::Postgres ? 'ident' : 'string',
                    $offset,
                );
                $tokens[] = $quoted['token'];
                $offset = $quoted['next'];
                continue;
            }
            if ($dialect === MigrationDialect::Mysql && $char === '`') {
                $quoted = self::quotedToken($sql, $offset, '`', false, 'ident', $offset);
                $tokens[] = $quoted['token'];
                $offset = $quoted['next'];
                continue;
            }
            if ($dialect === MigrationDialect::Postgres && $char === '$') {
                $quoted = self::dollarToken($sql, $offset);
                $tokens[] = $quoted['token'];
                $offset = $quoted['next'];
                continue;
            }
            if (self::isWordStart($char)) {
                $end = $offset + 1;
                while ($end < $length && self::isWordPart($sql[$end])) {
                    ++$end;
                }
                $tokens[] = self::token('word', substr($sql, $offset, $end - $offset));
                $offset = $end;
                continue;
            }
            if (ctype_digit($char)) {
                $end = $offset + 1;
                while ($end < $length && (ctype_digit($sql[$end]) || $sql[$end] === '.')) {
                    ++$end;
                }
                $tokens[] = self::token('number', substr($sql, $offset, $end - $offset));
                $offset = $end;
                continue;
            }
            $tokens[] = self::token('symbol', $char);
            ++$offset;
        }

        return $tokens;
    }

    private static function lineCommentEnd(string $sql, int $offset, MigrationDialect $dialect): int
    {
        $length = strlen($sql);
        for ($position = $offset; $position < $length; ++$position) {
            $char = $sql[$position];
            if ($char !== "\n" && !($dialect === MigrationDialect::Postgres && $char === "\r")) {
                continue;
            }
            $end = $position + 1;
            if ($dialect === MigrationDialect::Postgres && $char === "\r" && $end < $length && $sql[$end] === "\n") {
                ++$end;
            }

            return $end;
        }

        return $length;
    }

    /** @return SqlToken */
    private static function token(string $kind, string $raw, ?string $text = null): array
    {
        return ['kind' => $kind, 'text' => $text ?? $raw, 'raw' => $raw];
    }

    /**
     * @return array{token: SqlToken, next: int}
     */
    private static function quotedToken(
        string $sql,
        int $quoteOffset,
        string $quote,
        bool $backslashEscapes,
        string $kind,
        int $rawOffset,
    ): array {
        $length = strlen($sql);
        $text = '';
        $position = $quoteOffset + 1;
        while ($position < $length) {
            $char = $sql[$position];
            $next = $position + 1 < $length ? $sql[$position + 1] : '';
            if ($backslashEscapes && $char === '\\' && $next !== '') {
                $text .= $char . $next;
                $position += 2;
                continue;
            }
            if ($char === $quote) {
                if ($next === $quote) {
                    $text .= $quote;
                    $position += 2;
                    continue;
                }
                $end = $position + 1;

                return [
                    'token' => self::token($kind, substr($sql, $rawOffset, $end - $rawOffset), $text),
                    'next' => $end,
                ];
            }
            $text .= $char;
            ++$position;
        }

        throw new MigrationException('migration SQL contains an unterminated quoted string or identifier');
    }

    /**
     * PostgreSQL dollar-quoted string。tag 按大小写敏感匹配；迁移 SQL 不支持
     * 位置参数等其他美元号记号，不能确认是完整 dollar quote 时一律拒绝。
     *
     * @return array{token: SqlToken, next: int}
     */
    private static function dollarToken(string $sql, int $offset): array
    {
        $length = strlen($sql);
        $next = $offset + 1 < $length ? $sql[$offset + 1] : '';
        if ($next === '$') {
            $opener = '$$';
            $contentStart = $offset + 2;
        } else {
            if (!self::isWordStart($next) || ctype_digit($next)) {
                throw new MigrationException('migration SQL contains unsupported dollar-token syntax');
            }
            $tagEnd = $offset + 1;
            while ($tagEnd < $length && self::isWordPart($sql[$tagEnd]) && $sql[$tagEnd] !== '$') {
                ++$tagEnd;
            }
            if ($tagEnd >= $length || $sql[$tagEnd] !== '$') {
                throw new MigrationException('migration SQL contains unsupported dollar-token syntax');
            }
            $opener = substr($sql, $offset, $tagEnd - $offset + 1);
            $contentStart = $tagEnd + 1;
        }
        $closing = strpos($sql, $opener, $contentStart);
        if ($closing === false) {
            throw new MigrationException('migration SQL contains an unterminated dollar-quoted string');
        }
        $end = $closing + strlen($opener);

        return [
            'token' => self::token(
                'string',
                substr($sql, $offset, $end - $offset),
                substr($sql, $contentStart, $closing - $contentStart),
            ),
            'next' => $end,
        ];
    }

    private static function blockCommentEnd(string $sql, int $offset, bool $nested): int
    {
        $length = strlen($sql);
        $position = $offset + 2;
        $depth = 1;
        while ($position < $length) {
            if ($nested && substr($sql, $position, 2) === '/*') {
                ++$depth;
                $position += 2;
                continue;
            }
            if (substr($sql, $position, 2) === '*/') {
                --$depth;
                $position += 2;
                if ($depth === 0) {
                    return $position;
                }
                continue;
            }
            ++$position;
        }

        throw new MigrationException('migration SQL contains an unterminated block comment');
    }

    /**
     * MySQL 的 -- 行注释要求第二个短横后紧跟空白或控制字符，避免把 1--2 当注释。
     */
    private static function isMysqlDashComment(string $sql, int $offset): bool
    {
        if ($sql[$offset] !== '-' || ($sql[$offset + 1] ?? '') !== '-') {
            return false;
        }
        $after = $sql[$offset + 2] ?? '';

        return $after === '' || ctype_space($after) || $after === "\0";
    }

    private static function isWordStart(string $char): bool
    {
        return $char !== '' && (ctype_alpha($char) || $char === '_' || ord($char) >= 128);
    }

    private static function isWordPart(string $char): bool
    {
        return $char !== '' && (ctype_alnum($char) || in_array($char, ['_', '$'], true) || ord($char) >= 128);
    }
}
