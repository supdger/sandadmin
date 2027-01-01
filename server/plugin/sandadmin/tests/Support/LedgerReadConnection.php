<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\MigrationLedger;

/** 在真实账本读取完成后同步执行竞争操作，不用定时等待制造竞态。 */
final class LedgerReadConnection extends Connection
{
    /** @var ?\Closure(): void */
    public ?\Closure $afterLedgerRead = null;

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);
        if ($this->afterLedgerRead !== null
            && str_starts_with($query, 'SELECT namespace, version, filename, checksum, direction, status,')
            && str_contains($query, MigrationLedger::TABLE)) {
            $callback = $this->afterLedgerRead;
            $this->afterLedgerRead = null;
            $callback();
        }

        return $rows;
    }
}
