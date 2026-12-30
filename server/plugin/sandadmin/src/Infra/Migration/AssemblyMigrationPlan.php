<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Sandadmin\Infra\AssemblyManifestLoader;

/**
 * 统一迁移账本的 catalog/schema 组装器。
 * 宿主与激活装配声明的随包插件必须作为一个整体进入执行器；只加载宿主会让
 * 已有插件账本行被一致性检查误判为缺失文件。
 */
final class AssemblyMigrationPlan
{
    /**
     * 按当前激活装配收集随包插件迁移；无激活装配或装配没有插件时退化为宿主自身计划。
     *
     * @return array{0: MigrationCatalog, 1: MigrationSchema}
     */
    public static function forActiveAssembly(string $serverRoot, MigrationDialect $dialect): array
    {
        $driver = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $pluginMigrationDirs = [];
        $manifest = AssemblyManifestLoader::active($serverRoot);
        $rawVersions = is_array($manifest) && is_array($manifest['plugin_versions'] ?? null)
            ? $manifest['plugin_versions']
            : [];
        $apps = [];
        foreach ($rawVersions as $app => $version) {
            if (is_string($app) && is_string($version) && preg_match('/^[a-z0-9][a-z0-9-]*$/', $app) === 1 && $app !== 'sandadmin') {
                $apps[] = $app;
            }
        }
        sort($apps, SORT_STRING);
        foreach ($apps as $app) {
            $migrationDir = rtrim($serverRoot, '/') . '/plugin/' . $app . '/database/migrations/' . $driver;
            if (!is_dir($migrationDir) || is_link($migrationDir)) {
                continue;
            }
            $sqlFiles = glob($migrationDir . '/*.sql');
            if (is_array($sqlFiles) && $sqlFiles !== []) {
                $pluginMigrationDirs[$app] = $migrationDir;
            }
        }

        return self::forMigrationDirs($serverRoot, $dialect, $pluginMigrationDirs);
    }

    /**
     * 合并宿主与显式插件迁移目录。插件 schema 只能声明自己的 namespace，
     * 宿主 schema 仍保持权威，不用文件邻近关系猜多目录清单。
     *
     * @param array<string, string> $pluginMigrationDirs 插件 app => 方言迁移目录
     * @return array{0: MigrationCatalog, 1: MigrationSchema}
     */
    public static function forMigrationDirs(string $serverRoot, MigrationDialect $dialect, array $pluginMigrationDirs): array
    {
        $driver = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $hostBase = rtrim($serverRoot, '/') . '/plugin/sandadmin/database/migrations';
        $hostDir = $driver === 'mysql' ? $hostBase . '/mysql' : $hostBase;
        $hostSchemaFile = $hostDir . '/schema-contract.json';
        if (!is_dir($hostDir) || is_link($hostDir) || !is_file($hostSchemaFile) || is_link($hostSchemaFile)) {
            throw new \RuntimeException('host migration directory or schema contract missing');
        }

        $hostSchema = MigrationSchema::fromFile($hostSchemaFile, $dialect);
        if ($pluginMigrationDirs === []) {
            return [MigrationCatalog::load(['host' => $hostDir]), $hostSchema];
        }
        $mergedDocument = $hostSchema->document();
        if (!is_array($mergedDocument['namespaces'] ?? null)) {
            throw new \RuntimeException('host migration schema contract missing namespaces');
        }
        foreach ($pluginMigrationDirs as $app => $migrationDir) {
            $schemaFile = $migrationDir . '/schema-contract.json';
            if (!is_file($schemaFile) || is_link($schemaFile)) {
                throw new \RuntimeException('bundled plugin migration schema contract missing: ' . $app);
            }
            $pluginSchema = MigrationSchema::fromFile($schemaFile, $dialect);
            $pluginDocument = $pluginSchema->document();
            $pluginNamespaces = $pluginDocument['namespaces'] ?? null;
            if (!is_array($pluginNamespaces)) {
                throw new \RuntimeException('bundled plugin migration schema contract missing namespaces: ' . $app);
            }
            $namespace = $pluginNamespaces[$app] ?? null;
            if (!is_array($namespace)) {
                throw new \RuntimeException('bundled plugin migration schema contract missing namespace: ' . $app);
            }
            $mergedDocument['namespaces'][$app] = $namespace;
        }

        $sources = ['host' => $hostDir];
        foreach ($pluginMigrationDirs as $app => $migrationDir) {
            $sources[$app] = $migrationDir;
        }

        return [MigrationCatalog::load($sources), MigrationSchema::fromDocument($mergedDocument)];
    }
}
