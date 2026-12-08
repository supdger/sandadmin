<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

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
                    throw TransferException::parseFailed($line, 'JSON 数组存在多余逗号或缺少元素');
                }
                if ($this->hasTrailing($cursor, $line, $quota)) {
                    throw TransferException::parseFailed($line, 'JSON 数组闭合后存在多余内容');
                }
                return;
            }
            if ($char === ',') {
                if ($expectValue) {
                    throw TransferException::parseFailed($line, 'JSON 数组存在多余逗号');
                }
                $expectValue = true;
                continue;
            }
            if (!$expectValue) {
                throw TransferException::parseFailed($line, 'JSON 数组元素之间缺少逗号');
            }
            if ($char !== '{') {
                throw TransferException::parseFailed($line, 'JSON 数组元素必须是对象');
            }
            $rowLine = $line;
            $raw = $this->readObject($cursor, $line, $quota, $char, $rowLine);
            yield new ImportRow($rowLine, $this->decodeRow($raw, $rowLine), $cursor->bytes(), $raw);
            $expectValue = false;
            $hasElement = true;
        }

        throw TransferException::parseFailed($line, 'JSON 数组未闭合');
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
            throw TransferException::parseFailed($line, 'JSON 无法解析');
        }
        if (!is_array($decoded)) {
            throw TransferException::parseFailed($line, 'JSON 记录必须是对象');
        }
        $row = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw TransferException::parseFailed($line, 'JSON 对象字段名必须是字符串');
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
                    throw TransferException::parseFailed($rowLine, 'JSON 括号不匹配');
                }
            }

            $next = $cursor->next();
            if ($next === null) {
                throw TransferException::parseFailed($rowLine, 'JSON 对象未闭合');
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
