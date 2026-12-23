<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 本地 .env 读取器：按需取单个键，不把整份环境文件载入内存。 */
final class DotEnvReader
{
    public static function value(string $key, string $file): ?string
    {
        $process = getenv($key);
        if (is_string($process) && trim($process) !== '') {
            return trim($process);
        }
        $super = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        if (is_string($super) && trim($super) !== '') {
            return trim($super);
        }
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                $parsed = self::parseLine($line);
                if ($parsed !== null && $parsed[0] === $key) {
                    return $parsed[1];
                }
            }
        } finally {
            fclose($handle);
        }

        return null;
    }

    /** @return array{string, string}|null */
    private static function parseLine(string $line): ?array
    {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return null;
        }
        if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $trimmed, $match) !== 1) {
            return null;
        }
        $raw = trim($match[2]);
        if (preg_match('/^"((?:\\\\.|[^"])*)"/', $raw, $quoted) === 1) {
            return [$match[1], stripcslashes($quoted[1])];
        }
        if (preg_match("/^'([^']*)'/", $raw, $quoted) === 1) {
            return [$match[1], $quoted[1]];
        }
        $withoutComment = preg_replace('/\s+#.*$/', '', $raw);
        $value = trim(is_string($withoutComment) ? $withoutComment : $raw);

        return $value === '' ? null : [$match[1], $value];
    }
}
