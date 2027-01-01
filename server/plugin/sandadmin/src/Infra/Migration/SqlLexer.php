<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 迁移 SQL 唯一的方言词法：拆句、校验和步骤清单都以它的边界为准。
 * 前提是 PostgreSQL 开启 standard_conforming_strings，MySQL 未开启
 * NO_BACKSLASH_ESCAPES 与 ANSI_QUOTES；执行器建连后会强制核对。
 */
final class SqlLexer
{
    private const SPACES = " \t\n\r\f\v";

    /** @return list<SqlToken> */
    public static function tokenize(string $sql, MigrationDialect $dialect): array
    {
        if (preg_match('/[\x00-\x08\x0E-\x1F\x7F]/', $sql) === 1) {
            throw new MigrationException('迁移 SQL 含控制字符，语句边界无法确认');
        }
        $postgres = $dialect === MigrationDialect::Postgres;
        $tokens = [];
        $length = strlen($sql);
        $offset = 0;
        $afterEscape = false;
        while ($offset < $length) {
            $token = self::nextToken($sql, $offset, $postgres);
            if (!$token->isBlank()) {
                if ($afterEscape && $token->kind === SqlToken::STRING) {
                    // PG 的跨行续接字符串沿用前一段的转义规则，单独切分会算错引号
                    throw new MigrationException('迁移 SQL 禁止续接 E 转义字符串，语句边界无法确认');
                }
                $afterEscape = $postgres && $token->kind === SqlToken::STRING
                    && strncasecmp($token->text, "E'", 2) === 0;
            }
            $tokens[] = $token;
            $offset += strlen($token->text);
        }

        return $tokens;
    }

    private static function nextToken(string $sql, int $offset, bool $postgres): SqlToken
    {
        $char = $sql[$offset];
        $pair = substr($sql, $offset, 2);
        if (str_contains(self::SPACES, $char)) {
            return new SqlToken(SqlToken::SPACE, substr($sql, $offset, strspn($sql, self::SPACES, $offset)));
        }
        if ($pair === '--' && ($postgres || self::isSpaceAt($sql, $offset + 2))) {
            return self::lineComment($sql, $offset, $postgres);
        }
        if ($char === '#' && !$postgres) {
            return self::lineComment($sql, $offset, false);
        }
        if ($pair === '/*') {
            return self::blockComment($sql, $offset, $postgres);
        }
        if ($char === "'") {
            return self::quotedToken($sql, $offset, 0, !$postgres, SqlToken::STRING);
        }
        if ($char === '"') {
            return self::quotedToken($sql, $offset, 0, !$postgres, $postgres ? SqlToken::QUOTED : SqlToken::STRING);
        }
        if ($char === '`' && !$postgres) {
            return self::quotedToken($sql, $offset, 0, false, SqlToken::QUOTED);
        }
        if ($postgres && ($pair === "E'" || $pair === "e'")) {
            return self::quotedToken($sql, $offset, 1, true, SqlToken::STRING);
        }
        if ($postgres && preg_match('/\G\$(?:[A-Za-z_\x80-\xFF][A-Za-z0-9_\x80-\xFF]*)?\$/', $sql, $match, 0, $offset) === 1) {
            return self::dollarString($sql, $offset, $match[0]);
        }
        $number = $postgres
            ? '/\G[0-9]+(?:\.[0-9]*)?(?:[eE][+-]?[0-9]+)?/'
            : '/\G[0-9]+(?:\.[0-9]*)?(?:[eE][+-]?[0-9]+)?(?![A-Za-z0-9_$\x80-\xFF])/';
        if (preg_match($number, $sql, $match, 0, $offset) === 1) {
            return new SqlToken(SqlToken::NUMBER, $match[0]);
        }
        $word = $postgres
            ? '/\G[A-Za-z_\x80-\xFF][A-Za-z0-9_$\x80-\xFF]*/'
            : '/\G[A-Za-z0-9_$\x80-\xFF]+/';
        if (preg_match($word, $sql, $match, 0, $offset) === 1) {
            return new SqlToken(SqlToken::WORD, $match[0]);
        }

        return new SqlToken(SqlToken::SYMBOL, $char);
    }

    /** PostgreSQL 的行注释遇到 CR 或 LF 都结束，MySQL 只认 LF。 */
    private static function lineComment(string $sql, int $offset, bool $postgres): SqlToken
    {
        $length = strcspn($sql, $postgres ? "\r\n" : "\n", $offset);

        return new SqlToken(SqlToken::COMMENT, substr($sql, $offset, $length));
    }

    /** PostgreSQL 的块注释可以嵌套，MySQL 遇到第一个结束符就关闭。 */
    private static function blockComment(string $sql, int $offset, bool $postgres): SqlToken
    {
        $depth = 1;
        $cursor = $offset + 2;
        while ($depth > 0) {
            if (preg_match($postgres ? '~/\*|\*/~' : '~\*/~', $sql, $match, PREG_OFFSET_CAPTURE, $cursor) !== 1) {
                throw new MigrationException('迁移 SQL 存在未闭合的块注释');
            }
            $depth += $match[0][0] === '*/' ? -1 : 1;
            $cursor = $match[0][1] + 2;
        }
        $text = substr($sql, $offset, $cursor - $offset);
        $isExecutable = !$postgres && preg_match('~^/\*M?!~i', $text) === 1;

        return new SqlToken($isExecutable ? SqlToken::EXECUTABLE : SqlToken::COMMENT, $text);
    }

    private static function quotedToken(string $sql, int $offset, int $prefix, bool $hasEscape, string $kind): SqlToken
    {
        $quote = $sql[$offset + $prefix];
        $length = strlen($sql);
        $cursor = $offset + $prefix + 1;
        while ($cursor < $length) {
            $char = $sql[$cursor];
            if ($hasEscape && $char === '\\') {
                $cursor += 2;
                continue;
            }
            if ($char !== $quote) {
                ++$cursor;
                continue;
            }
            if (($sql[$cursor + 1] ?? '') === $quote) {
                $cursor += 2;
                continue;
            }

            return new SqlToken($kind, substr($sql, $offset, $cursor + 1 - $offset));
        }

        throw new MigrationException('迁移 SQL 存在未闭合的引号');
    }

    private static function dollarString(string $sql, int $offset, string $tag): SqlToken
    {
        $end = strpos($sql, $tag, $offset + strlen($tag));
        if ($end === false) {
            throw new MigrationException('迁移 SQL 存在未闭合的美元引用');
        }

        return new SqlToken(SqlToken::STRING, substr($sql, $offset, $end + strlen($tag) - $offset));
    }

    private static function isSpaceAt(string $sql, int $offset): bool
    {
        return $offset >= strlen($sql) || str_contains(self::SPACES, $sql[$offset]);
    }
}
