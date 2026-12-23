<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

use Dotenv\Dotenv;

/** 本地 .env 读取器：复用宿主 phpdotenv 语义，但不写入进程环境。 */
final class DotEnvReader
{
    public static function value(string $key, string $file): ?string
    {
        $fileValue = self::fileValue($key, $file);
        if ($fileValue !== null) {
            return $fileValue;
        }
        $process = getenv($key);
        if (is_string($process) && trim($process) !== '') {
            return trim($process);
        }
        $super = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        if (is_string($super) && trim($super) !== '') {
            return trim($super);
        }

        return null;
    }

    private static function fileValue(string $key, string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $values = Dotenv::createArrayBacked(dirname($file), basename($file))->load();
        $value = $values[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
