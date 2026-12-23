<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;

/** 本地 .env 读取器：复用宿主 phpdotenv 语义，但不写入进程环境。 */
final class DotEnvReader
{
    public static function value(string $key, string $file): ?string
    {
        $fileValue = self::fileValue($key, $file);
        if ($fileValue !== null) {
            return $fileValue;
        }

        return self::processValue($key);
    }

    public static function fileValue(string $key, string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $content = file_get_contents($file);
        if (!is_string($content)) {
            return null;
        }
        $adapterOption = ArrayAdapter::create();
        if (!$adapterOption->isDefined()) {
            return null;
        }
        $adapter = $adapterOption->get();
        foreach (self::referencedNames($content) as $name) {
            $processValue = self::processValue($name);
            if ($processValue !== null) {
                $adapter->write($name, $processValue);
            }
        }
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter($adapter)->make();
        try {
            $values = Dotenv::create($repository, dirname($file), basename($file))->load();
        } catch (ExceptionInterface) {
            throw new DotEnvReadException('.env 解析失败；原始配置内容已隐藏，请修正后重试');
        }
        $value = $values[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** @return list<non-empty-string> */
    private static function referencedNames(string $content): array
    {
        preg_match_all('/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/', $content, $matches);
        $names = $matches[1];
        sort($names);

        return array_values(array_unique($names));
    }

    public static function processValue(string $key): ?string
    {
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
}
