<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 迁移文件的语句拆分器：按 SqlLexer 的方言词法在顶层分号处切开，
 * 校验、步骤清单与逐条执行共用同一份结果。
 * 不处理 DELIMITER 重定义，迁移文件禁写存储过程和触发器。
 */
final class SqlStatementSplitter
{
    /**
     * @return list<string> 去掉头尾空白的非空语句，顺序与原文件一致；注释并入所属语句
     */
    public static function split(string $sql, MigrationDialect $dialect): array
    {
        $statements = [];
        $buffer = '';
        $hasStatement = false;
        foreach (SqlLexer::tokenize($sql, $dialect) as $token) {
            if ($token->isSymbol(';')) {
                if ($hasStatement) {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                $hasStatement = false;
                continue;
            }
            $hasStatement = $hasStatement || !$token->isBlank();
            $buffer .= $token->text;
        }
        if ($hasStatement) {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /** 去掉语句前部的注释与空白，只用于识别语句类型。 */
    public static function withoutLeadingComments(string $statement, MigrationDialect $dialect): string
    {
        $offset = 0;
        foreach (SqlLexer::tokenize($statement, $dialect) as $token) {
            if (!$token->isBlank()) {
                break;
            }
            $offset += strlen($token->text);
        }

        return substr($statement, $offset);
    }
}
