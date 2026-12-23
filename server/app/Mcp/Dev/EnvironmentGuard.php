<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/**
 * 开发 MCP 启动环境硬闸。
 *
 * 只接受明确标注为 development 的本机开发构建；APP_ENV、生产标记、
 * 编译制品清单任一项异常都拒绝启动。
 */
final class EnvironmentGuard
{
    public const CODE_PRODUCTION_ENV = 'SAND_DEV_MCP_PRODUCTION_ENV';

    public const CODE_PRODUCTION_BUILD = 'SAND_DEV_MCP_PRODUCTION_BUILD';

    public const CODE_DEV_MARKER_MISSING = 'SAND_DEV_MCP_DEV_MARKER_MISSING';

    /** @throws ProductionEnvironmentException */
    public static function assertDevEnvironment(?string $appEnv, string $serverRoot): void
    {
        if ($appEnv !== null && in_array(strtolower(trim($appEnv)), ['production', 'prod'], true)) {
            throw new ProductionEnvironmentException(
                self::CODE_PRODUCTION_ENV,
                '开发 MCP 禁止在生产环境启动：APP_ENV=' . $appEnv,
            );
        }

        $serverRoot = rtrim($serverRoot, DIRECTORY_SEPARATOR);
        if (is_file($serverRoot . '/.sand-production-release') || is_file($serverRoot . '/.sand-release')) {
            throw new ProductionEnvironmentException(
                self::CODE_PRODUCTION_BUILD,
                '开发 MCP 禁止在生产发行包内启动：检出生产发行标记文件',
            );
        }

        $manifestFile = $serverRoot . '/build-manifest.json';
        $manifest = is_file($manifestFile) ? file_get_contents($manifestFile) : false;
        $decoded = is_string($manifest) ? json_decode($manifest, true) : null;
        if (!is_array($decoded) || ($decoded['build_kind'] ?? null) !== 'development') {
            throw new ProductionEnvironmentException(
                self::CODE_PRODUCTION_BUILD,
                '开发 MCP 只允许在 build_kind=development 的开发构建内启动',
            );
        }

        if (!is_file($serverRoot . '/.sand-dev-build')) {
            throw new ProductionEnvironmentException(
                self::CODE_DEV_MARKER_MISSING,
                '开发 MCP 缺少 .sand-dev-build 开发标记；生产发行包应整包剔除 App\\Mcp\\Dev',
            );
        }
    }

    /** @throws ProductionEnvironmentException */
    public static function assertFromEnvironment(string $serverRoot): void
    {
        $value = getenv('APP_ENV');
        $appEnv = is_string($value) && trim($value) !== '' ? $value : null;
        if ($appEnv === null) {
            $envValue = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? null;
            $appEnv = is_string($envValue) && trim($envValue) !== '' ? $envValue : null;
        }
        if ($appEnv === null) {
            $appEnv = self::readAppEnvFromDotEnv(rtrim($serverRoot, DIRECTORY_SEPARATOR) . '/.env');
        }
        self::assertDevEnvironment($appEnv, $serverRoot);
    }

    private static function readAppEnvFromDotEnv(string $file): ?string
    {
        $content = is_file($file) && is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;
        if (!is_array($content)) {
            return null;
        }
        foreach ($content as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_starts_with($trimmed, 'APP_ENV=')) {
                continue;
            }
            $value = trim(substr($trimmed, strlen('APP_ENV=')));
            $value = trim($value, "\"'");

            return $value === '' ? null : $value;
        }

        return null;
    }
}
