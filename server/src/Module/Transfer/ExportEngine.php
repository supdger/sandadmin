<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

/** 安全流式导出引擎；每批写出后立即丢弃批次，不保留结果集。 */
final class ExportEngine
{
    public function __construct(private readonly ExportCellCodec $codec)
    {
    }

    /**
     * @param list<ExportColumn> $columns
     */
    public function run(
        ExportSource $source,
        ExportAccess $access,
        array $columns,
        StreamOutput $output,
        ExportRequest $request,
    ): ExportSummary {
        if ($source->orgKey() !== $request->orgKey) {
            throw TransferException::orgMismatch();
        }
        $allowed = [];
        foreach ($columns as $column) {
            if ($column->permission === null || $access->allows($column->permission)) {
                $allowed[] = $column;
            }
        }
        if ($allowed === []) {
            throw TransferException::noColumns();
        }

        $labels = [];
        foreach ($allowed as $column) {
            $labels[] = $column->label;
        }
        $this->writeLine($output, $labels);

        $cursor = null;
        $rowsWritten = 0;
        $batchCount = 0;
        do {
            $batch = $source->batch($cursor, $request->batchSize);
            if ($batch->rows === [] && $batch->nextCursor !== null) {
                throw TransferException::badValue('cursor', ErrorText::detail('empty_batch_cannot_advance_cursor'));
            }
            if ($batch->nextCursor !== null && $batch->nextCursor === $cursor) {
                throw TransferException::badValue('cursor', ErrorText::detail('cursor_not_advanced'));
            }
            foreach ($batch->rows as $row) {
                $cells = [];
                foreach ($allowed as $column) {
                    $value = $row[$column->key] ?? null;
                    $cells[] = $column->isSensitive ? ErrorText::detail('redacted_placeholder') : $this->cell($value);
                }
                $this->writeLine($output, $cells);
                $rowsWritten++;
            }
            $batchCount++;
            $cursor = $batch->nextCursor;
        } while ($cursor !== null);

        $keys = [];
        foreach ($allowed as $column) {
            $keys[] = $column->key;
        }

        return new ExportSummary($rowsWritten, $batchCount, $keys);
    }

    /** @param list<string> $cells */
    private function writeLine(StreamOutput $output, array $cells): void
    {
        $parts = [];
        foreach ($cells as $cell) {
            $parts[] = $this->codec->encode($cell);
        }
        $line = implode(',', $parts) . "\r\n";
        $length = strlen($line);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($output->resource(), substr($line, $offset));
            if ($written === false || $written === 0) {
                throw TransferException::invalidStream();
            }
            $offset += $written;
        }
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            if (is_float($value) && !is_finite($value)) {
                throw TransferException::badValue('cell', ErrorText::detail('finite_float_required'));
            }

            return (string) $value;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        throw TransferException::badValue('cell', ErrorText::detail('export_value_type_unsupported'));
    }
}
