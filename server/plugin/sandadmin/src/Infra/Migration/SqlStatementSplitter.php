<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * MySQL 迁移文件的语句拆分器：pdo_mysql 的 PDO::exec 一次执行多语句的行为
 * 依赖驱动细节、失败时无法界定执行到哪一句，迁移改走逐条执行。
 * 仅用于迁移目录受控 SQL：不处理 DELIMITER 重定义（迁移文件禁写存储过程、
 * 触发器），正确识别单双引号、反引号、行注释、块注释、反斜杠与双写引号转义。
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
                // MySQL 默认 sql_mode 下反斜杠是字符串转义符（迁移库不开 NO_BACKSLASH_ESCAPES）
                if ($char === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        // 双写引号转义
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
     * MySQL 的 -- 行注释要求第二个短横后紧跟空白或控制字符，避免把 1--2 当注释。
     */
    private static function isDashCommentStart(string $sql, int $offset): bool
    {
        if ($sql[$offset] !== '-' || ($sql[$offset + 1] ?? '') !== '-') {
            return false;
        }
        $after = $sql[$offset + 2] ?? '';

        return $after === '' || ctype_space($after) || $after === "\0";
    }
}
