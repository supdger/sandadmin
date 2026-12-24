<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDOException;
use PDOStatement;

/**
 * 裸 PDOStatement 的可失效间接壳：DBAL 语句与结果只持有租约，不直接钉住
 * 物理会话。进程账本丢弃一代物理会话时把该代租约全部作废，此后任何读写
 * 都明确失败，旧会话的内存与连接引用随之真正释放。
 */
final class PdoStatementLease
{
    private ?PDOStatement $statement;

    public function __construct(PDOStatement $statement)
    {
        $this->statement = $statement;
    }

    /** 租约作废后取裸语句一律抛 PDO 异常，由调用方按 DBAL 驱动异常转换。 */
    public function statement(): PDOStatement
    {
        $statement = $this->statement;
        if (!$statement instanceof PDOStatement) {
            $error = new PDOException('数据库物理会话已更替，语句或结果已作废');
            $error->errorInfo = ['HY000', 0, 'stale prepared statement'];
            throw $error;
        }

        return $statement;
    }

    /** 作废后立刻放下裸语句引用；重复作废幂等。 */
    public function invalidate(): void
    {
        $this->statement = null;
    }
}
