<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

/**
 * CSV 单元格编码。输入保持原文不裁剪；电子表格会把开头的公式前缀当成公式，
 * 所以在原文最前面补文本标记，逗号、换行和双引号仍按 CSV 规则转义。
 */
final class CsvCellCodec
{
    /** @var list<string> */
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', '＝', '＋', '－', '＠', '−'];

    private function __construct()
    {
    }

    public static function encode(string $value): string
    {
        $safe = self::hasFormulaPrefix($value) ? "'" . $value : $value;

        return '"' . str_replace('"', '""', $safe) . '"';
    }

    private static function hasFormulaPrefix(string $value): bool
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return true;
        }
        $probe = preg_replace('/\A[\x00-\x20\pZ\p{Cc}\p{Cf}]+/u', '', $value);
        if (!is_string($probe)) {
            $probe = ltrim($value, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\t\n\x0B\f\r\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F ");
        }
        if ($probe === '') {
            return false;
        }

        return in_array(mb_substr($probe, 0, 1, 'UTF-8'), self::FORMULA_PREFIXES, true);
    }
}
