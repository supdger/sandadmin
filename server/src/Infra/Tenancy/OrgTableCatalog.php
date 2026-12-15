<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

/** 从宿主迁移识别带 org_id 的组织隔离表，供 PHPStan 门禁做表级判定。 */
final class OrgTableCatalog
{
    /** @return list<string> */
    public static function fromMigrations(string $dir): array
    {
        if (!is_dir($dir)) {
            throw new \RuntimeException('迁移目录不存在，无法生成组织隔离表清单');
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && str_ends_with($item->getFilename(), '.sql')) {
                $files[] = $item->getPathname();
            }
        }
        sort($files);
        $tables = [];
        foreach ($files as $file) {
            if (str_ends_with($file, '.down.sql')) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException('无法读取迁移文件，组织隔离表清单生成失败');
            }
            foreach (self::tablesIn($sql) as $table) {
                $tables[$table] = true;
            }
        }
        $names = array_keys($tables);
        sort($names);

        return $names;
    }

    /** @return list<string> */
    public static function tablesIn(string $sql): array
    {
        $parts = preg_split('/\bcreate\s+table\b/i', $sql);
        if ($parts === false) {
            return [];
        }
        array_shift($parts);
        $tables = [];
        foreach ($parts as $part) {
            if (preg_match('/^\s+(?:if\s+not\s+exists\s+)?["`]?([a-zA-Z][a-zA-Z0-9_]*)["`]?/i', $part, $match) !== 1) {
                continue;
            }
            $end = strpos($part, ';');
            $statement = $end === false ? $part : substr($part, 0, $end);
            if (preg_match('/\borg_id\b/i', $statement) === 1) {
                $tables[] = strtolower($match[1]);
            }
        }

        return array_values(array_unique($tables));
    }
}
