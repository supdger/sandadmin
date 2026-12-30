<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 生成区、手写区、共享生成物与迁移命名空间的路径判定。 */
final class PathPolicy
{
    public const KIND_GENERATED = 'generated';

    public const KIND_MIGRATION = 'migration';

    public const KIND_MANUAL = 'manual';

    /** @throws WriteGuardException */
    public static function normalizeRelativePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标路径必须是仓库内相对路径');
        }
        if (str_contains($path, "\0") || str_contains($path, '../') || str_ends_with($path, '/..') || $path === '..') {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标路径不能越过仓库根目录');
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new WriteGuardException('WRITE_PATH_INVALID', '目标路径不能包含上级目录');
            }
            $parts[] = $part;
        }
        if ($parts === []) {
            throw new WriteGuardException('WRITE_PATH_INVALID', '目标路径不能为空');
        }

        return implode('/', $parts);
    }

    public static function classify(string $relativePath): string
    {
        $path = str_replace('\\', '/', $relativePath);
        if (!GeneratedZonePolicy::allowsControlledWrite($path)) {
            return self::KIND_MANUAL;
        }
        if (self::isMigrationPath($path)) {
            return self::KIND_MIGRATION;
        }

        return self::KIND_GENERATED;
    }

    public static function isMigrationPath(string $relativePath): bool
    {
        return self::migrationDetails($relativePath) !== null;
    }

    /**
     * 按 MigrationCatalog 正式命名规则解析迁移文件。
     *
     * @return array{directory: string, file: string, up_file: string, version: string, direction: 'up'|'down'}|null
     */
    public static function migrationDetails(string $relativePath): ?array
    {
        $path = str_replace('\\', '/', $relativePath);
        if (preg_match(
            '#^(server/plugin/[^/]+/database/migrations/(?:mysql/)?)([^/]+\.sql)$#',
            $path,
            $matches,
        ) !== 1) {
            return null;
        }
        $directory = $matches[1];
        $file = $matches[2];
        $direction = null;
        $version = null;
        if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $file, $upMatch) === 1) {
            $direction = 'up';
            $version = $upMatch[1];
            $upFile = $file;
        } elseif (preg_match('/^(\d{4})_[a-z0-9_]+\.down\.sql$/', $file, $downMatch) === 1) {
            $direction = 'down';
            $version = $downMatch[1];
            $upFile = substr($file, 0, -9) . '.sql';
        } else {
            return null;
        }
        if ($version === '0000') {
            return null;
        }

        return [
            'directory' => $directory,
            'file' => $file,
            'up_file' => $upFile,
            'version' => $version,
            'direction' => $direction,
        ];
    }

    public static function sharedLockName(string $relativePath): ?string
    {
        $path = str_replace('\\', '/', $relativePath);
        if (GeneratedZonePolicy::isGeneratedFile($path)) {
            return 'shared:' . $path;
        }

        return null;
    }

    public static function migrationLockName(string $relativePath): ?string
    {
        $details = self::migrationDetails($relativePath);
        if ($details === null) {
            return null;
        }

        return 'migration:' . $details['directory'];
    }
}
