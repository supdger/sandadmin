<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\Transfer\ImportTransactionControl;
use Sandadmin\Module\Transfer\TransferException;

/** DBAL 连接的导入事务所有权；同一连接一次只允许一个导入事务。 */
final class DbalImportTransaction implements ImportTransactionControl
{
    private bool $active = false;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function begin(): void
    {
        if ($this->active || $this->connection->isTransactionActive()) {
            throw TransferException::badValue('transaction', '导入事务必须独占数据库连接');
        }
        $this->connection->beginTransaction();
        $this->active = true;
    }

    public function commit(): void
    {
        if (!$this->active) {
            throw TransferException::badValue('transaction', '导入事务尚未开始');
        }
        try {
            $this->connection->commit();
        } finally {
            $this->active = false;
        }
    }

    public function rollBack(): void
    {
        if (!$this->active) {
            return;
        }
        try {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        } finally {
            $this->active = false;
        }
    }
}
