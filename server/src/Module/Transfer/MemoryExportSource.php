<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/** 内存数据源只供测试与开发替身使用；生产实现按游标分批查库。 */
final class MemoryExportSource implements ExportSource
{
    /** @var list<array<string, mixed>> */
    private array $rows;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(
        private readonly string $orgKey,
        array $rows,
    ) {
        $this->rows = $rows;
    }

    public function orgKey(): string
    {
        return $this->orgKey;
    }

    public function batch(?string $cursor, int $limit): ExportBatch
    {
        $offset = 0;
        if ($cursor !== null) {
            if (preg_match('/\A\d+\z/', $cursor) !== 1) {
                throw TransferException::badValue('cursor', '游标格式非法');
            }
            $offset = (int) $cursor;
        }
        $rows = array_slice($this->rows, $offset, $limit);
        $next = $offset + count($rows);
        $nextCursor = $next < count($this->rows) ? (string) $next : null;

        return new ExportBatch($rows, $nextCursor);
    }
}
