<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Webman\Context;

/** Illuminate/Capsule 已建连接的收尾断言；只读现有连接表与请求连接槽，不为断言新建连接。 */
final class IlluminateTransactionGuard
{
    public static function assertNoTransaction(): void
    {
        $dirty = false;
        foreach (self::collectConnections() as $connection) {
            if ($connection->transactionLevel() < 1) {
                continue;
            }
            $dirty = true;
            try {
                $connection->rollBack(0);
            } catch (\Throwable) {
                // 连接已断时事务计数由 Illuminate 自己复位，当前违例仍需失败。
            }
            try {
                $connection->disconnect();
            } catch (\Throwable) {
                // 收尾断言优先，清理异常不覆盖原始违例。
            }
        }
        if ($dirty) {
            throw new TransactionResidueException('请求结束存在未提交事务，已回滚并拒绝复用该执行结果');
        }
    }

    /** @return list<Connection> */
    private static function collectConnections(): array
    {
        $connections = [];
        if (class_exists(Model::class)) {
            $resolver = Model::getConnectionResolver();
            if ($resolver instanceof DatabaseManager) {
                foreach ($resolver->getConnections() as $connection) {
                    $connections[spl_object_id($connection)] = $connection;
                }
            }
        }
        if (!class_exists(Context::class)) {
            return array_values($connections);
        }
        $context = Context::get();
        if (!$context instanceof \ArrayObject) {
            return array_values($connections);
        }
        foreach ($context as $key => $connection) {
            if (!is_string($key) || !str_starts_with($key, 'database.connections.')) {
                continue;
            }
            if ($connection instanceof Connection) {
                $connections[spl_object_id($connection)] = $connection;
            }
        }

        return array_values($connections);
    }
}
