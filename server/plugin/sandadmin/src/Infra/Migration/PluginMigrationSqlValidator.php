<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 插件迁移 SQL 许可范围校验器（P0-08）：只放行能完整解析、且目标都登记在
 * 本插件名下的声明式 DDL。执行器只发送本类返回的语句，不回头读原文件。
 */
final class PluginMigrationSqlValidator
{
    /**
     * 校验整份迁移 SQL；宿主文件只拆句，插件文件不合规直接抛 MigrationException。
     *
     * @return list<string> 可交给数据库逐条执行的语句
     */
    public static function assertAllowed(
        string $sql,
        MigrationOwnershipScope $scope,
        MigrationDialect $dialect,
        ?PluginTargetVerifier $targetVerifier = null,
    ): array {
        $statements = SqlStatementSplitter::split($sql, $dialect);
        if ($scope->isHost()) {
            return $statements;
        }
        if (!$scope->hasOwnershipRegistry()) {
            throw new MigrationException("插件 {$scope->namespace} 缺少审定对象所有权登记，禁止执行迁移 SQL");
        }
        if ($statements === []) {
            throw new MigrationException("插件 {$scope->namespace} 迁移文件不包含有效 SQL 语句");
        }
        foreach ($statements as $statement) {
            $parser = new PluginStatementParser(
                SqlLexer::tokenize($statement, $dialect),
                $scope,
                $dialect,
                $targetVerifier,
            );
            $parser->parse();
        }

        return $statements;
    }
}
