<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

/** 把单条合法 JSON 解析成带对象/数组类型标签的 canonical 结构。 */
final class JsonTypeParser
{
    private int $offset = 0;

    public function parse(string $text): mixed
    {
        $this->offset = 0;
        $value = $this->readValue($text);
        $this->skipSpace($text);
        if ($this->offset !== strlen($text)) {
            throw new \JsonException(ErrorText::detail('json_trailing_content'));
        }

        return $value;
    }

    private function readValue(string $text): mixed
    {
        $this->skipSpace($text);
        if ($this->offset >= strlen($text)) {
            throw new \JsonException(ErrorText::detail('json_value_missing'));
        }

        return match ($text[$this->offset]) {
            '{' => $this->readObject($text),
            '[' => $this->readArray($text),
            '"' => $this->readString($text),
            't' => $this->readLiteral($text, 'true', true),
            'f' => $this->readLiteral($text, 'false', false),
            'n' => $this->readLiteral($text, 'null', null),
            default => $this->readNumber($text),
        };
    }

    /** @return array{object: array<array-key, mixed>} */
    private function readObject(string $text): array
    {
        $this->offset++;
        $values = [];
        $this->skipSpace($text);
        if ($this->consume($text, '}')) {
            return ['object' => $values];
        }
        while (true) {
            $this->skipSpace($text);
            $key = $this->readString($text);
            $this->skipSpace($text);
            $this->expect($text, ':');
            $values[$key] = $this->readValue($text);
            $this->skipSpace($text);
            if ($this->consume($text, '}')) {
                ksort($values);

                return ['object' => $values];
            }
            $this->expect($text, ',');
        }
    }

    /** @return array{list: list<mixed>} */
    private function readArray(string $text): array
    {
        $this->offset++;
        $values = [];
        $this->skipSpace($text);
        if ($this->consume($text, ']')) {
            return ['list' => $values];
        }
        while (true) {
            $values[] = $this->readValue($text);
            $this->skipSpace($text);
            if ($this->consume($text, ']')) {
                return ['list' => $values];
            }
            $this->expect($text, ',');
        }
    }

    private function readString(string $text): string
    {
        $this->expect($text, '"');
        $start = $this->offset - 1;
        $escaped = false;
        while ($this->offset < strlen($text)) {
            $char = $text[$this->offset];
            if ($escaped) {
                $escaped = false;
                $this->offset++;
                continue;
            }
            if ($char === '\\') {
                $escaped = true;
                $this->offset++;
                continue;
            }
            if ($char === '"') {
                $this->offset++;
                $token = substr($text, $start, $this->offset - $start);
                $decoded = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
                if (!is_string($decoded)) {
                    throw new \JsonException(ErrorText::detail('json_string_parse_failed'));
                }

                return $decoded;
            }
            if (ord($char) < 0x20) {
                throw new \JsonException(ErrorText::detail('json_string_unescaped_control_character'));
            }
            $this->offset++;
        }

        throw new \JsonException(ErrorText::detail('json_string_unclosed'));
    }

    private function readNumber(string $text): int|float
    {
        if (preg_match('/\G-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?/', $text, $matches, 0, $this->offset) !== 1) {
            throw new \JsonException(ErrorText::detail('json_number_format_invalid'));
        }
        $token = $matches[0];
        $this->offset += strlen($token);
        $decoded = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
        if (!is_int($decoded) && !is_float($decoded)) {
            throw new \JsonException(ErrorText::detail('json_number_parse_failed'));
        }

        return $decoded;
    }

    private function readLiteral(string $text, string $literal, mixed $value): mixed
    {
        $length = strlen($literal);
        for ($index = 0; $index < $length; $index++) {
            if (($text[$this->offset + $index] ?? null) !== $literal[$index]) {
                throw new \JsonException(ErrorText::detail('json_literal_invalid'));
            }
        }
        $this->offset += $length;

        return $value;
    }

    private function skipSpace(string $text): void
    {
        while ($this->offset < strlen($text) && in_array($text[$this->offset], [' ', "\t", "\r", "\n"], true)) {
            $this->offset++;
        }
    }

    private function consume(string $text, string $expected): bool
    {
        if (($text[$this->offset] ?? null) !== $expected) {
            return false;
        }
        $this->offset++;

        return true;
    }

    private function expect(string $text, string $expected): void
    {
        if (!$this->consume($text, $expected)) {
            throw new \JsonException(ErrorText::detail('json_missing_prefix') . $expected);
        }
    }
}
