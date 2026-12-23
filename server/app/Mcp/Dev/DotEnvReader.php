<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\Adapter\ServerConstAdapter;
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
        $adapterOption = ArrayAdapter::create();
        if (!$adapterOption->isDefined()) {
            return null;
        }
        $repository = RepositoryBuilder::createWithNoAdapters()
            ->addAdapter($adapterOption->get())
            ->addReader(ServerConstAdapter::class)
            ->addReader(EnvConstAdapter::class)
            ->addReader(PutenvAdapter::class)
            ->make();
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
