<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;

/** 记录锁查询顺序；SQLite 单连接没有锁语义，执行前只剥掉 FOR UPDATE。 */
final class OrderProbeConnection extends Connection
{
    /** @var list<string> */
    private array $queries = [];

    /** @return list<string> */
    public function queries(): array
    {
        return $this->queries;
    }

    /** @param array<string, mixed> $params */
    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        $this->queries[] = $sql;
        $sql = str_replace(' FOR UPDATE', '', $sql);

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function getDatabasePlatform(): AbstractPlatform
    {
        return new PostgreSQLPlatform();
    }
}
