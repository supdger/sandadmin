<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\Transfer\ImportBatchWriter;
use Sandadmin\Module\Transfer\ImportField;

/**
 * DBAL 批次写入器。已有外层导入事务时直接加入外层事务；没有外层事务时
 * 每批自开事务，保证单批整体成功或整体失败。
 *
 * @phpstan-import-type ImportValue from ImportField
 */
final class DbalImportBatchWriter implements ImportBatchWriter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly DbalImportRowWriter $rowWriter,
    ) {
    }

    /** @param list<array<string, ImportValue>> $rows */
    public function write(array $rows, string $orgKey, string $kind): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->writeRows($rows, $orgKey, $kind);

            return;
        }

        $this->connection->beginTransaction();
        try {
            $this->writeRows($rows, $orgKey, $kind);
            $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            throw $error;
        }
    }

    /** @param list<array<string, ImportValue>> $rows */
    private function writeRows(array $rows, string $orgKey, string $kind): void
    {
        foreach ($rows as $row) {
            $this->rowWriter->write($this->connection, $row, $orgKey, $kind);
        }
    }
}
