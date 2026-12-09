<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

/** SandIAM 行值类型收口；数据库驱动差异只在进入领域前处理。 */
final class IamSql
{
    private function __construct()
    {
    }

    public static function str(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new \RuntimeException('Database row field is not a string');
    }

    public static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new \RuntimeException('Database row field is not an integer');
    }

    public static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1') {
            return true;
        }
        if ($value === 0 || $value === '0') {
            return false;
        }

        throw new \RuntimeException('Database row field is not a boolean');
    }

    /**
     * @param array<string, mixed>|false $row
     * @return array<string, mixed>|null
     */
    public static function row(array|false $row): ?array
    {
        return $row === false ? null : $row;
    }

    public static function timeStamp(mixed $value): int
    {
        $text = self::str($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?$/', $text) === 1) {
            $text .= ' UTC';
        }
        $time = strtotime($text);
        if ($time === false) {
            throw new \RuntimeException('Database time field cannot be parsed');
        }

        return $time;
    }
}
