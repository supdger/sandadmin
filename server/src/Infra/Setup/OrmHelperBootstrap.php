<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * think-orm PostgreSQL 辅助对象引导：legacy 兼容层用 think-orm 读 information_schema，
 * 依赖随 think-orm 分发的 pgsql_type/table_msg 函数与 tablestruct 复合类型。
 * 幂等：对象齐备即跳过；半残缺状态拒绝静默修复，报出人工恢复点。
 */
final class OrmHelperBootstrap
{
    private const TYPE_NAME = 'public.tablestruct';
    private const FUNCTIONS = [
        'public.pgsql_type(character varying)',
        'public.table_msg(character varying)',
        'public.table_msg(character varying,character varying)',
    ];

    public static function ensure(Connection $connection, string $serverRoot): bool
    {
        $dialect = SqlDialect::fromConnection($connection);
        if (!$dialect->isPostgresql()) {
            return false;
        }

        $typeExists = $connection->fetchOne('SELECT to_regtype(?) IS NOT NULL', [self::TYPE_NAME]);
        $typeExists = in_array($typeExists, [true, 1, '1', 't'], true);
        /** @var list<string> $missing */
        $missing = [];
        foreach (self::FUNCTIONS as $signature) {
            $found = $connection->fetchOne('SELECT to_regprocedure(?) IS NOT NULL', [$signature]);
            if (!in_array($found, [true, 1, '1', 't'], true)) {
                $missing[] = $signature;
            }
        }
        if ($typeExists) {
            if ($missing === []) {
                return false;
            }
            throw new SetupException(
                'think-orm 辅助类型存在但函数缺失（' . implode('、', $missing) . '），库处于半残缺状态；'
                . '请人工核对后执行 vendor/topthink/think-orm/src/db/connector/pgsql12.sql 修复',
            );
        }

        $file = $serverRoot . '/vendor/topthink/think-orm/src/db/connector/pgsql12.sql';
        $sql = file_get_contents($file);
        if (!is_string($sql) || !str_contains($sql, 'tablestruct') || !str_contains($sql, 'table_msg')) {
            throw new SetupException('think-orm PostgreSQL 辅助脚本不可读或内容异常：' . $file);
        }
        // pgsql12.sql 整体在一个事务里执行：任一语句失败全部回滚，不留半残缺。
        $connection->beginTransaction();
        try {
            $connection->executeStatement($sql);
            $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw new SetupException('think-orm PostgreSQL 辅助对象创建失败，已整体回滚：' . $error->getMessage(), 0, $error);
        }

        return true;
    }
}
