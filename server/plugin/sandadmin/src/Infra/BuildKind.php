<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 构建形态判定。只认构建清单里的 build_kind：
 * 严格等于 development 才是未编译开发构建，其余情况一律按编译制品处理。
 * 环境变量可被部署方误配或伪造，不参与判定。
 */
final class BuildKind
{
    public const MANIFEST_FILE = 'build-manifest.json';

    private function __construct()
    {
    }

    public static function compiled(?KernelPaths $paths = null): bool
    {
        $resolved = $paths ?? KernelPaths::detect();

        return self::compiledForFile($resolved->hostRoot(self::MANIFEST_FILE));
    }

    public static function isDevelopment(?KernelPaths $paths = null): bool
    {
        $resolved = $paths ?? KernelPaths::detect();

        return self::isDevelopmentForFile($resolved->hostRoot(self::MANIFEST_FILE));
    }

    public static function compiledForHost(string $hostRoot): bool
    {
        return self::compiledForFile(rtrim(str_replace('\\', '/', $hostRoot), '/') . '/' . self::MANIFEST_FILE);
    }

    public static function isDevelopmentForHost(string $hostRoot): bool
    {
        return !self::compiledForHost($hostRoot);
    }

    public static function isDevelopmentForFile(string $file): bool
    {
        return !self::compiledForFile($file);
    }

    public static function compiledForFile(string $file): bool
    {
        $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        if (!is_string($content)) {
            return true;
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return true;
        }

        return ($decoded['build_kind'] ?? null) !== 'development';
    }
}
