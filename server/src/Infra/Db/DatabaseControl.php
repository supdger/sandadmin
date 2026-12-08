<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDO;
use PDOStatement;
use Sandadmin\Infra\Db\Observation\ObservingPdo;

/** 数据库连接控制面 SQL：身份核验、会话初始化与探活不进入业务 SQL 观测。 */
final class DatabaseControl
{
    private function __construct()
    {
    }

    public static function query(PDO $pdo, string $sql): PDOStatement|false
    {
        if ($pdo instanceof SlowQueryPdo || $pdo instanceof ObservingPdo) {
            return $pdo->queryUnobserved($sql);
        }

        return $pdo->query($sql);
    }

    public static function exec(PDO $pdo, string $sql): int|false
    {
        if ($pdo instanceof SlowQueryPdo || $pdo instanceof ObservingPdo) {
            return $pdo->execUnobserved($sql);
        }

        return $pdo->exec($sql);
    }
}
