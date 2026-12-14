<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Transfer\ExportBatch;
use Sandadmin\Module\Transfer\ExportSource;
use Sandadmin\Module\Transfer\TransferException;

/** keyset 游标导出源；组织条件与单调游标都在 SQL 内强制执行，不一次取回全量结果。 */
final class DbalExportSource implements ExportSource
{
    private readonly SqlDialect $dialect;

    /**
     * @param list<string> $columns
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $orgKey,
        private readonly string $table,
        private readonly array $columns,
        private readonly string $orgColumn = 'org_key',
        private readonly string $cursorColumn = 'id',
    ) {
        if ($columns === []) {
            throw TransferException::badValue('columns', '导出列不能为空');
        }
        $this->dialect = SqlDialect::fromConnection($connection);
    }

    public function orgKey(): string
    {
        return $this->orgKey;
    }

    public function batch(?string $cursor, int $limit): ExportBatch
    {
        if ($limit < 1 || $limit > 500) {
            throw TransferException::badValue('limit', '导出批次必须在 1 到 500 行之间');
        }
        if ($cursor !== null && ($cursor === '' || strlen($cursor) > 128 || str_contains($cursor, "\0"))) {
            throw TransferException::badValue('cursor', '数据库导出游标必须是 1 到 128 字节且不含 NUL');
        }

        $select = [];
        foreach (array_merge([$this->cursorColumn], $this->columns) as $column) {
            $select[$column] = $this->dialect->identifier($column);
        }
        $sql = 'SELECT ' . implode(', ', $select)
            . ' FROM ' . $this->dialect->identifier($this->table)
            . ' WHERE ' . $this->dialect->identifier($this->orgColumn) . ' = :org_key';
        $params = ['org_key' => $this->orgKey];
        if ($cursor !== null) {
            $sql .= ' AND ' . $this->dialect->identifier($this->cursorColumn) . ' > :cursor';
            $params['cursor'] = $cursor;
        }
        $sql .= ' ORDER BY ' . $this->dialect->identifier($this->cursorColumn) . ' ASC LIMIT ' . ($limit + 1);

        $rows = $this->connection->fetchAllAssociative($sql, $params);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $nextCursor = null;
        if ($hasMore) {
            $lastCursor = $rows[count($rows) - 1][$this->cursorColumn] ?? null;
            if (!is_int($lastCursor) && !is_string($lastCursor) && !is_float($lastCursor)) {
                throw new \RuntimeException('数据库返回了非法导出游标');
            }
            $nextCursor = (string) $lastCursor;
        }

        return new ExportBatch($rows, $nextCursor);
    }
}
