<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

/** 逐字符 CSV 流式读取；只保留当前行，支持带引号的多行单元格。 */
final class CsvStreamReader implements ImportReader
{
    public function rows(StreamInput $input, ImportQuota $quota): iterable
    {
        $header = null;
        foreach ($this->records($input, $quota) as $record) {
            if ($header === null) {
                $header = $this->header($record['fields'], $record['line']);
                continue;
            }
            $values = [];
            foreach ($header as $index => $name) {
                $values[$name] = $record['fields'][$index] ?? null;
            }
            if (count($record['fields']) > count($header)) {
                $values['_extra'] = implode(',', array_slice($record['fields'], count($header)));
            }

            yield new ImportRow($record['line'], $values, $record['bytes']);
        }
        if ($header === null) {
            throw TransferException::parseFailed(1, ErrorText::detail('csv_header_missing'));
        }
    }

    /**
     * @return iterable<array{line: int, fields: list<string>, bytes: int}>
     */
    private function records(StreamInput $input, ImportQuota $quota): iterable
    {
        $cursor = new StreamCursor($input);
        $line = 1;
        $rowLine = 1;
        $row = [];
        $field = '';
        $state = 'normal';
        $isFieldStart = true;
        $hasRow = false;

        while (($char = $cursor->next()) !== null) {
            $quota->checkBytes($cursor->bytes());
            if ($state === 'in_quotes') {
                $hasRow = true;
                if ($char === '"') {
                    $state = 'quote_end';
                    continue;
                }
                if ($char === "\r" || $char === "\n") {
                    $field .= $cursor->readNewline($char);
                    $quota->checkBytes($cursor->bytes());
                    $line++;
                    continue;
                }
                $field .= $char;
                continue;
            }

            if ($state === 'quote_end') {
                if ($char === '"') {
                    $field .= '"';
                    $state = 'in_quotes';
                    continue;
                }
                if ($char === ',') {
                    [$row, $field, $isFieldStart] = $this->endField($row, $field);
                    $state = 'normal';
                    continue;
                }
                if ($char === "\r" || $char === "\n") {
                    $cursor->readNewline($char);
                    $quota->checkBytes($cursor->bytes());
                    $line++;
                    $row[] = $field;
                    yield ['line' => $rowLine, 'fields' => $row, 'bytes' => $cursor->bytes()];
                    [$row, $field, $isFieldStart, $hasRow, $rowLine] = [[], '', true, false, $line];
                    $state = 'normal';
                    continue;
                }

                throw TransferException::parseFailed($line, ErrorText::detail('extra_characters_after_quote'));
            }

            if ($isFieldStart && $char === '"') {
                $state = 'in_quotes';
                $isFieldStart = false;
                $hasRow = true;
                continue;
            }
            if ($char === ',') {
                [$row, $field, $isFieldStart] = $this->endField($row, $field);
                $hasRow = true;
                continue;
            }
            if ($char === "\r" || $char === "\n") {
                $cursor->readNewline($char);
                $quota->checkBytes($cursor->bytes());
                $line++;
                $row[] = $field;
                yield ['line' => $rowLine, 'fields' => $row, 'bytes' => $cursor->bytes()];
                [$row, $field, $isFieldStart, $hasRow, $rowLine] = [[], '', true, false, $line];
                continue;
            }
            $field .= $char;
            $isFieldStart = false;
            $hasRow = true;
        }

        if ($state === 'in_quotes') {
            throw TransferException::parseFailed($rowLine, ErrorText::detail('quote_unclosed'));
        }
        if ($hasRow || $field !== '' || $row !== []) {
            $row[] = $field;
            yield ['line' => $rowLine, 'fields' => $row, 'bytes' => $cursor->bytes()];
        }
    }

    /**
     * @param list<string> $row
     *
     * @return array{list<string>, string, bool}
     */
    private function endField(array $row, string $field): array
    {
        $row[] = $field;

        return [$row, '', true];
    }

    /**
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private function header(array $fields, int $line): array
    {
        if ($fields === []) {
            throw TransferException::parseFailed($line, ErrorText::detail('csv_header_missing'));
        }
        $seen = [];
        foreach ($fields as $name) {
            if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
                throw TransferException::parseFailed($line, ErrorText::detail('header_field_snake_case_required'));
            }
            if (isset($seen[$name])) {
                throw TransferException::parseFailed($line, ErrorText::detail('header_field_duplicate_prefix') . $name);
            }
            $seen[$name] = true;
        }

        return $fields;
    }
}
