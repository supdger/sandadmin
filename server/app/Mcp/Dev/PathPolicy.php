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

    /** @var list<string> */
    private const SHARED_GENERATED_FILES = [
        'admin-web/src/api/v1/contract.generated.ts',
        'server/plugin/sandadmin/config/connection-budget.generated.json',
        'server/plugin/sandadmin/config/plugin-routes.generated.json',
        'server/plugin/sandadmin/config/route.generated.php',
        'server/plugin/sandadmin/database/migrations/mysql/schema-contract.json',
        'server/plugin/sandadmin/database/migrations/schema-contract.json',
    ];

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
        if (self::isMigrationPath($path)) {
            return self::KIND_MIGRATION;
        }
        if (in_array($path, self::SHARED_GENERATED_FILES, true)) {
            return self::KIND_GENERATED;
        }
        $base = basename($path);
        if (str_contains($base, '.generated.') || str_contains($path, '/Generated/') || str_contains($path, '/generated/')) {
            return self::KIND_GENERATED;
        }

        return self::KIND_MANUAL;
    }

    public static function isMigrationPath(string $relativePath): bool
    {
        return preg_match(
            '#^server/plugin/[^/]+/database/migrations/(?:mysql/)?\d{4}[A-Za-z0-9_]*(?:\.down)?\.sql$#',
            str_replace('\\', '/', $relativePath),
        ) === 1;
    }

    public static function sharedLockName(string $relativePath): ?string
    {
        $path = str_replace('\\', '/', $relativePath);
        if (in_array($path, self::SHARED_GENERATED_FILES, true)) {
            return 'shared:' . $path;
        }
        if (preg_match('#^server/plugin/[^/]+/src/Contract/Generated/[^/]+\.php$#', $path) === 1) {
            return 'shared:' . $path;
        }
        if (preg_match('#^server/plugin/[^/]+/tests/Contract/Generated/[^/]+\.php$#', $path) === 1) {
            return 'shared:' . $path;
        }

        return null;
    }

    public static function migrationLockName(string $relativePath): ?string
    {
        $path = str_replace('\\', '/', $relativePath);
        if (!self::isMigrationPath($path)) {
            return null;
        }
        if (preg_match('#^(server/plugin/[^/]+/database/migrations/(?:mysql/)?)#', $path, $matches) !== 1) {
            return null;
        }

        return 'migration:' . $matches[1];
    }
}
