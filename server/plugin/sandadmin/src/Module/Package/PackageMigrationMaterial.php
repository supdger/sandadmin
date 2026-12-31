<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 受控迁移恢复材料：验包通过的 SQL 与 schema-contract 以 base64 随 journal 落盘。
 * 执行或前滚前重新解码、重跑结构清单与对象归属校验，再物化到 work-dir 的隔离目录；
 * 恢复过程绝不直接相信插件运行目录里可被替换的迁移文件。
 */
final class PackageMigrationMaterial
{
    /**
     * 从刚解包且已完成验包的暂存目录捕捉全部受控迁移材料。
     *
     * @return array<string, string> 包内相对路径 => base64 内容
     */
    public static function capture(string $payloadRoot, PluginPackageManifest $manifest): array
    {
        if ($manifest->migrations === null) {
            return [];
        }
        $materials = [];
        foreach ($manifest->migrations->uniqueDirectories() as $directory) {
            $root = $payloadRoot . '/' . $directory;
            if (!is_dir($root) || is_link($root)) {
                throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $item) {
                if (!$item instanceof \SplFileInfo) {
                    continue;
                }
                if ($item->isLink()) {
                    throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
                }
                if (!$item->isFile()) {
                    continue;
                }
                $fullPath = $item->getPathname();
                $relative = str_replace('\\', '/', substr($fullPath, strlen($payloadRoot) + 1));
                $bytes = file_get_contents($fullPath);
                if ($bytes === false || $relative === '') {
                    throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
                }
                $materials[$relative] = base64_encode($bytes);
            }
        }
        ksort($materials, SORT_STRING);

        return $materials;
    }

    /**
     * journal 中的材料形状与 base64 必须全部可逆；任一损坏都不允许降级读取运行目录。
     *
     * @param array<array-key, mixed> $materials
     * @return array<string, string>|null 包内相对路径 => 原始字节
     */
    public static function decode(array $materials): ?array
    {
        if ($materials === [] || array_is_list($materials)) {
            return null;
        }
        $decoded = [];
        foreach ($materials as $path => $encoded) {
            if (!is_string($path) || !is_string($encoded)) {
                return null;
            }
            try {
                $segments = SafeFs::normalizeSegments($path);
            } catch (\Throwable) {
                return null;
            }
            if ($segments === [] || implode('/', $segments) !== $path) {
                return null;
            }
            $bytes = base64_decode($encoded, true);
            if ($bytes === false) {
                return null;
            }
            $decoded[$path] = $bytes;
        }
        ksort($decoded, SORT_STRING);

        return $decoded;
    }

    /**
     * 从材料中的正向迁移文件名推导版本集合；材料损坏返回 null，绝不猜。
     *
     * @param array<string, string> $materials
     * @param ?string $directory 只统计该迁移目录直属 SQL；null 为全部材料
     * @return list<string>|null
     */
    public static function migrationVersions(array $materials, ?string $directory = null): ?array
    {
        $decoded = self::decode($materials);
        if ($decoded === null) {
            return null;
        }
        $prefix = $directory === null ? null : $directory . '/';
        $versions = [];
        foreach ($decoded as $path => $_) {
            if ($prefix !== null) {
                if (!str_starts_with($path, $prefix)) {
                    continue;
                }
                if (str_contains(substr($path, strlen($prefix)), '/')) {
                    continue;
                }
            }
            $base = basename($path);
            if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $base, $match) === 1) {
                $versions[$match[1]] = true;
            }
        }
        // 纯数字键在 PHP 数组里会坍成 int，账本版本比较统一按字符串
        $result = array_map(static fn (int|string $key): string => (string) $key, array_keys($versions));
        sort($result, SORT_STRING);

        return $result;
    }

    /**
     * 恢复前重建验包结论：schema-contract 摘要/steps 与每条 SQL 的对象归属都重新核验。
     *
     * @param array<string, string> $materials
     */
    public static function assertVerified(PluginPackageManifest $manifest, array $materials): void
    {
        $decoded = self::decode($materials);
        if ($decoded === null || $manifest->migrations === null) {
            throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
        }
        foreach ($manifest->migrations->directories as $driver => $directory) {
            $prefix = $directory . '/';
            $contract = $decoded[$prefix . 'schema-contract.json'] ?? null;
            if (!is_string($contract)) {
                throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
            }
            $sqlFiles = [];
            foreach ($decoded as $path => $bytes) {
                if (!str_starts_with($path, $prefix)) {
                    continue;
                }
                $sub = substr($path, strlen($prefix));
                if (str_contains($sub, '/')) {
                    // 与验包同口径：子路径属于另一个已声明且嵌套的方言目录时归那个目录管
                    $nestedCovered = false;
                    foreach ($manifest->migrations->directories as $otherDirectory) {
                        if ($otherDirectory !== $directory && str_starts_with($otherDirectory, $directory . '/')
                            && str_starts_with($path, $otherDirectory . '/')) {
                            $nestedCovered = true;
                            break;
                        }
                    }
                    if ($nestedCovered) {
                        continue;
                    }
                    throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
                }
                if (str_ends_with($sub, '.sql')) {
                    if (preg_match('/^\d{4}_[a-z0-9_]+(\.down)?\.sql$/', $sub) !== 1) {
                        throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
                    }
                    $sqlFiles[$sub] = $bytes;
                }
            }
            if ($sqlFiles === []) {
                throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
            }
            $problems = PackageArchive::validateMigrationMaterial($contract, $driver, $manifest, $sqlFiles, $prefix);
            if ($problems !== []) {
                throw new \RuntimeException(implode('；', $problems));
            }
        }
    }

    /**
     * 前滚前要求运行目录中的受控迁移文件仍与验包材料逐字节一致。
     * 虽然真正执行只使用 journal 材料，但现场被替换本身说明插件目录不可信；
     * 此时必须先拒绝并保留日志，不能静默绕开被替换文件继续发送 SQL。
     *
     * @param array<string, string> $materials
     */
    public static function assertLiveMatches(string $payloadRoot, PluginPackageManifest $manifest, array $materials): void
    {
        $decoded = self::decode($materials);
        if ($decoded === null || $manifest->migrations === null) {
            throw new \RuntimeException(PackageText::message('operation_material_missing', ['app' => $manifest->app]));
        }
        foreach ($decoded as $path => $expected) {
            $fullPath = $payloadRoot . '/' . $path;
            if (!is_file($fullPath) || is_link($fullPath)) {
                throw new \RuntimeException(PackageText::message('operation_material_tampered', ['app' => $manifest->app]));
            }
            $actual = file_get_contents($fullPath);
            if (!is_string($actual) || !hash_equals($expected, $actual)) {
                throw new \RuntimeException(PackageText::message('operation_material_tampered', ['app' => $manifest->app]));
            }
        }
        foreach ($manifest->migrations->uniqueDirectories() as $directory) {
            $root = $payloadRoot . '/' . $directory;
            if (!is_dir($root) || is_link($root)) {
                throw new \RuntimeException(PackageText::message('operation_material_tampered', ['app' => $manifest->app]));
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $item) {
                if (!$item instanceof \SplFileInfo) {
                    continue;
                }
                if ($item->isLink()) {
                    throw new \RuntimeException(PackageText::message('operation_material_tampered', ['app' => $manifest->app]));
                }
                if (!$item->isFile()) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($payloadRoot) + 1));
                if (!array_key_exists($relative, $decoded)) {
                    throw new \RuntimeException(PackageText::message('operation_material_tampered', ['app' => $manifest->app]));
                }
            }
        }
    }

    /**
     * 把 journal 内已核验材料物化成 MigrationCatalog 可读取的隔离载荷根。
     * 调用方负责先清空 root；本方法只写，不 silently 保留旧文件。
     *
     * @param array<string, string> $materials
     */
    public static function write(string $root, string $manifestRaw, array $materials): void
    {
        $decoded = self::decode($materials);
        if ($decoded === null) {
            throw new \RuntimeException(PackageText::message('operation_material_undecodable'));
        }
        $safe = SafeFs::open($root, 0700);
        $safe->writeBytes('manifest.json', $manifestRaw, 0600);
        foreach ($decoded as $path => $bytes) {
            $safe->writeBytes($path, $bytes, 0600);
        }
    }
}
