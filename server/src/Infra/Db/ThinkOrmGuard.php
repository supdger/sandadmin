<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use think\db\PDOConnection;
use Webman\Context;

/**
 * ThinkORM 连接池收尾断言。连接本体会随 Webman Context 归还池子，
 * 因此必须在归还前发现未收尾事务；先尽力回滚，再 close 重置连接内部
 * 事务计数，避免脏连接被下一个请求复用。
 */
final class ThinkOrmGuard
{
    public static function assertNoTransaction(): void
    {
        if (!class_exists(Context::class) || !class_exists(PDOConnection::class)) {
            return;
        }
        $context = Context::get();
        if (!$context instanceof \ArrayObject) {
            return;
        }
        $dirty = false;
        foreach ($context as $key => $connection) {
            if (!is_string($key) || !str_starts_with($key, 'think-orm.connections.')) {
                continue;
            }
            if (!$connection instanceof PDOConnection) {
                continue;
            }
            $pdo = $connection->getPdo();
            if (!$pdo instanceof \PDO || !$pdo->inTransaction()) {
                continue;
            }
            $dirty = true;
            try {
                // 收尾不是正常嵌套事务语义：物理 ROLLBACK 一次退出整棵事务树，
                // 再由 close 清零 ThinkORM 自己的嵌套计数。
                $pdo->rollBack();
            } catch (\Throwable) {
                // 连接已断时 close 仍是可靠清理路径。
            }
            try {
                $connection->close();
            } catch (\Throwable) {
                // 收尾断言优先，清理异常不覆盖原始违例。
            }
        }
        if ($dirty) {
            throw new TransactionResidueException('请求结束存在未提交事务，已回滚并拒绝复用该执行结果');
        }
    }
}
