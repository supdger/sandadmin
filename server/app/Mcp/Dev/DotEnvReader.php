<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 本地 .env 读取器：只取键值，不加载进进程环境。 */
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
        $values = self::read($file);

        return $values[$key] ?? null;
    }

    /** @return array<string, string> */
    public static function read(string $file): array
    {
        $lines = is_file($file) && is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;
        if (!is_array($lines)) {
            return [];
        }
        $values = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $trimmed, $match) !== 1) {
                continue;
            }
            $raw = trim($match[2]);
            if (preg_match('/^"((?:\\\\.|[^"])*)"/', $raw, $quoted) === 1) {
                $values[$match[1]] = stripcslashes($quoted[1]);
                continue;
            }
            if (preg_match("/^'([^']*)'/", $raw, $quoted) === 1) {
                $values[$match[1]] = $quoted[1];
                continue;
            }
            $withoutComment = preg_replace('/\s+#.*$/', '', $raw);
            $value = trim(is_string($withoutComment) ? $withoutComment : $raw);
            if ($value !== '') {
                $values[$match[1]] = $value;
            }
        }

        return $values;
    }
}
