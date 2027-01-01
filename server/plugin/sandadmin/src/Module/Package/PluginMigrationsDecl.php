<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Infra\File\SafeFsException;

/**
 * manifest.json 中的受控迁移声明（D02 / P0-14）：
 * - namespace 必须与插件 app 一致，严禁冒充 host 或其他插件；
 * - directories 按方言映射至载荷内相对目录（如 pgsql => database/migrations），
 *   只能声明 manifest.databases 的子集。
 */
final class PluginMigrationsDecl
{
    /**
     * @param array<string, string> $directories driver => 载荷内规范相对路径（无首尾斜杠）
     */
    public function __construct(
        public readonly string $namespace,
        public readonly array $directories,
    ) {
    }

    /**
     * @param list<string> $declaredDatabases
     * @return array{migrations: ?self, problems: list<string>, error_code: ?string}
     */
    public static function parse(mixed $raw, string $app, array $declaredDatabases): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return [
                'migrations' => null,
                'problems' => [PackageText::message('migrations_decl_not_object')],
                'error_code' => null,
            ];
        }

        $problems = [];
        $errorCode = null;
        $namespace = $raw['namespace'] ?? null;
        if (!is_string($namespace) || $namespace === '') {
            $problems[] = PackageText::message('migrations_decl_namespace_missing');
            $namespace = '';
        } elseif ($app !== '' && $namespace !== $app) {
            $problems[] = PackageText::message('migrations_decl_namespace_mismatch', ['app' => $app]);
            $errorCode = ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION;
        }

        $directories = [];
        $rawDirs = $raw['directories'] ?? null;
        if (!is_array($rawDirs) || array_is_list($rawDirs)) {
            $problems[] = PackageText::message('migrations_decl_dirs_invalid');
        } else {
            foreach ($rawDirs as $driver => $dir) {
                if (!is_string($driver) || !in_array($driver, ['pgsql', 'mysql'], true)) {
                    $problems[] = PackageText::message('migrations_decl_driver_invalid');
                    continue;
                }
                if ($declaredDatabases !== [] && !in_array($driver, $declaredDatabases, true)) {
                    $problems[] = PackageText::message('migrations_decl_driver_undeclared', ['driver' => $driver]);
                    continue;
                }
                if (!is_string($dir) || trim($dir) === '') {
                    $problems[] = PackageText::message('migrations_decl_dir_empty', ['driver' => $driver]);
                    continue;
                }
                $normalized = self::normalizeDir($dir);
                if ($normalized === null) {
                    $problems[] = PackageText::message('migrations_decl_dir_invalid', ['driver' => $driver, 'dir' => $dir]);
                    continue;
                }
                $directories[$driver] = $normalized;
            }
        }

        if ($problems !== []) {
            return ['migrations' => null, 'problems' => $problems, 'error_code' => $errorCode];
        }

        return [
            'migrations' => new self($namespace, $directories),
            'problems' => [],
            'error_code' => null,
        ];
    }

    /**
     * 判断载荷内相对路径是否落在某个已声明迁移目录之内。
     */
    public function coversRelativePath(string $relativePath): bool
    {
        $trimmed = ltrim($relativePath, '/');
        foreach ($this->directories as $dir) {
            if ($trimmed === $dir || str_starts_with($trimmed, $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断目录条目是否只是已登记迁移目录的父级容器。
     * zip 常会显式携带 database/migrations/ 这类中间目录；容器本身不是迁移文件，
     * 只要它的某个已声明子目录受控，就不应按未登记迁移路径拒绝。
     */
    public function coversContainerPath(string $relativePath): bool
    {
        $trimmed = trim($relativePath, '/');
        if ($trimmed === '') {
            return false;
        }
        foreach ($this->directories as $dir) {
            if (str_starts_with($dir, $trimmed . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> 去重后的全部受控迁移目录相对路径 */
    public function uniqueDirectories(): array
    {
        return array_values(array_unique(array_values($this->directories)));
    }

    private static function normalizeDir(string $dir): ?string
    {
        $trimmed = trim($dir, '/');
        if ($trimmed === '') {
            return null;
        }
        try {
            $segments = SafeFs::normalizeSegments($trimmed);
        } catch (SafeFsException) {
            return null;
        }
        if ($segments === []) {
            return null;
        }

        return implode('/', $segments);
    }
}
