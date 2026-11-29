<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;

/** Illuminate/Capsule 已建连接的收尾断言；只读现有连接表，不为断言新建连接。 */
final class IlluminateTransactionGuard
{
    public static function assertNoTransaction(): void
    {
        if (!class_exists(Model::class)) {
            return;
        }
        $resolver = Model::getConnectionResolver();
        if (!$resolver instanceof DatabaseManager) {
            return;
        }
        $dirty = false;
        foreach ($resolver->getConnections() as $connection) {
            if ($connection->transactionLevel() < 1) {
                continue;
            }
            $dirty = true;
            try {
                $connection->rollBack(0);
            } catch (\Throwable) {
                // 连接已断时事务计数由 Illuminate 自己复位，当前违例仍需失败。
            }
        }
        if ($dirty) {
            throw new TransactionResidueException('请求结束存在未提交事务，已回滚并拒绝复用该执行结果');
        }
    }
}
