<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use PDO;
use PDOException;

/** 真实双库连接探针：只让下一次回滚失败，底层服务端会话保持存活，用于验证隔离释放。 */
final class RollbackFailureProbePdo extends PDO
{
    private static bool $failNextRollback = false;

    public static function failNextRollback(): void
    {
        self::$failNextRollback = true;
    }

    public function rollBack(): bool
    {
        if (!self::$failNextRollback) {
            return parent::rollBack();
        }
        self::$failNextRollback = false;
        $error = new PDOException('注入的回滚失败');
        $error->errorInfo = ['HY000', 0, 'injected rollback failure'];

        throw $error;
    }
}
