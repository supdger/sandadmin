<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

/** JSON 流式读取；支持顶层对象数组与 NDJSON，两种形态都只保留当前记录。 */
final class JsonStreamReader implements ImportReader
{
    public function rows(StreamInput $input, ImportQuota $quota): iterable
    {
        $cursor = new StreamCursor($input);
        $line = 1;
        $first = $this->nextNonSpace($cursor, $line, $quota);
        if ($first === null) {
            return;
        }
        if ($first === '[') {
            yield from $this->arrayRows($cursor, $line, $quota);
            return;
        }
        $cursor->back($first);
        yield from $this->ndjsonRows($cursor, $line, $quota);
    }

    /** @return iterable<ImportRow> */
    private function arrayRows(StreamCursor $cursor, int &$line, ImportQuota $quota): iterable
    {
        $expectValue = true;
        $hasElement = false;
        while (($char = $this->nextNonSpace($cursor, $line, $quota)) !== null) {
            if ($char === ']') {
                if ($expectValue && $hasElement) {
                    throw TransferException::parseFailed($line, ErrorText::detail('json_array_extra_comma_or_missing_element'));
                }
                if ($this->hasTrailing($cursor, $line, $quota)) {
                    throw TransferException::parseFailed($line, ErrorText::detail('json_content_after_array_close'));
                }
                return;
            }
            if ($char === ',') {
                if ($expectValue) {
                    throw TransferException::parseFailed($line, ErrorText::detail('json_array_extra_comma'));
                }
                $expectValue = true;
                continue;
            }
            if (!$expectValue) {
                throw TransferException::parseFailed($line, ErrorText::detail('json_array_comma_missing'));
            }
            if ($char !== '{') {
                throw TransferException::parseFailed($line, ErrorText::detail('json_array_element_object_required'));
            }
            $rowLine = $line;
            $raw = $this->readObject($cursor, $line, $quota, $char, $rowLine);
            yield new ImportRow($rowLine, $this->decodeRow($raw, $rowLine), $cursor->bytes(), $raw);
            $expectValue = false;
            $hasElement = true;
        }

        throw TransferException::parseFailed($line, ErrorText::detail('json_array_unclosed'));
    }

    /** @return iterable<ImportRow> */
    private function ndjsonRows(StreamCursor $cursor, int &$line, ImportQuota $quota): iterable
    {
        while (true) {
            $rowLine = $line;
            $raw = $this->readLine($cursor, $line, $quota);
            if ($raw === null) {
                return;
            }
            $text = trim($raw);
            if ($text === '') {
                continue;
            }
            yield new ImportRow($rowLine, $this->decodeRow($text, $rowLine), $cursor->bytes(), $text);
        }
    }

    /** @return array<string, mixed> */
    private function decodeRow(string $raw, int $line): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw TransferException::parseFailed($line, ErrorText::detail('json_parse_failed'));
        }
        if (!is_array($decoded)) {
            throw TransferException::parseFailed($line, ErrorText::detail('json_record_object_required'));
        }
        $row = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw TransferException::parseFailed($line, ErrorText::detail('json_object_field_name_string_required'));
            }
            $row[$key] = $value;
        }

        return $row;
    }

    private function readObject(
        StreamCursor $cursor,
        int &$line,
        ImportQuota $quota,
        string $first,
        int $rowLine,
    ): string {
        $raw = '';
        $depth = 0;
        $quoted = false;
        $escaped = false;
        $char = $first;
        while (true) {
            if ($char === "\r" || $char === "\n") {
                $raw .= $cursor->readNewline($char);
                $quota->checkBytes($cursor->bytes());
                $line++;
            } else {
                $raw .= $char;
            }
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }
            } elseif ($char === '"') {
                $quoted = true;
            } elseif ($char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === '}' || $char === ']') {
                $depth--;
                if ($depth === 0) {
                    return $raw;
                }
                if ($depth < 0) {
                    throw TransferException::parseFailed($rowLine, ErrorText::detail('json_bracket_mismatch'));
                }
            }

            $next = $cursor->next();
            if ($next === null) {
                throw TransferException::parseFailed($rowLine, ErrorText::detail('json_object_unclosed'));
            }
            $quota->checkBytes($cursor->bytes());
            $char = $next;
        }
    }

    private function readLine(StreamCursor $cursor, int &$line, ImportQuota $quota): ?string
    {
        $raw = '';
        $hasText = false;
        while (($char = $cursor->next()) !== null) {
            $quota->checkBytes($cursor->bytes());
            $hasText = true;
            if ($char === "\r" || $char === "\n") {
                $cursor->readNewline($char);
                $quota->checkBytes($cursor->bytes());
                $line++;

                return $raw;
            }
            $raw .= $char;
        }

        return $hasText ? $raw : null;
    }

    private function hasTrailing(StreamCursor $cursor, int &$line, ImportQuota $quota): bool
    {
        return $this->nextNonSpace($cursor, $line, $quota) !== null;
    }

    private function nextNonSpace(StreamCursor $cursor, int &$line, ImportQuota $quota): ?string
    {
        while (($char = $cursor->next()) !== null) {
            $quota->checkBytes($cursor->bytes());
            if ($char === "\r" || $char === "\n") {
                $cursor->readNewline($char);
                $quota->checkBytes($cursor->bytes());
                $line++;
                continue;
            }
            if ($char === ' ' || $char === "\t") {
                continue;
            }

            return $char;
        }

        return null;
    }
}
