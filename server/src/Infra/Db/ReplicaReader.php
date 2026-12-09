<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Health\DatabaseMetrics;

/** 只读 SQL 执行边界：无原生连接、游标、锁读、多语句或存储过程入口。 */
final readonly class ReplicaReader
{
    public function __construct(
        private Connection $connection,
        private string $logicalName = 'host',
        private string $role = 'replica',
        private ?DatabaseMetrics $metrics = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll(SelectQuery $query): array
    {
        $started = microtime(true);
        $rows = $this->connection->fetchAllAssociative($query->sql, $query->params);
        $this->noteSlow($started);

        return $rows;
    }

    public function fetchOne(SelectQuery $query): mixed
    {
        $started = microtime(true);
        $value = $this->connection->fetchOne($query->sql, $query->params);
        $this->noteSlow($started);

        return $value;
    }

    private function noteSlow(float $started): void
    {
        $elapsedMs = (microtime(true) - $started) * 1000.0;
        if ($elapsedMs >= 1000.0) {
            $this->metrics?->noteSlowQuery($this->logicalName, $this->role);
        }
    }
}
