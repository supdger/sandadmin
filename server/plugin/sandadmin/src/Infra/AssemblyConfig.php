<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use Composer\Autoload\ClassLoader;
use Webman\Config;

/**
 * 按装配快照逐个装载已登记配置文件，语义与 Webman\Config::load 一致但不扫描目录。
 *
 * 验证后的快照冻结在当前进程启动上下文里，Worker fork 后仍使用同一实例。
 */
final class AssemblyConfig extends Config
{
    private const SNAPSHOT_KEY = 'assembly_snapshot';

    public static function snapshot(): ?AssemblySnapshot
    {
        $snapshot = Config::get(self::SNAPSHOT_KEY);

        return $snapshot instanceof AssemblySnapshot ? $snapshot : null;
    }

    /**
     * 拦住绕过校验入口的启动方式：开关已启用而快照未就位时拒绝继续加载配置。
     */
    public static function assertMounted(string $hostRoot): void
    {
        // 装配升级器必须先登记新插件才能重建下一代；它在本进程定义这个常量后，
        // 只读取容量配置，不启动服务。常量不能由 .env 或配置文件事后打开。
        if (defined('SAND_ASSEMBLY_MAINTENANCE_CONFIG')) {
            return;
        }
        if (self::snapshot() === null && KernelPaths::fromHostRoot($hostRoot)->assemblyEnabled()) {
            throw KernelLocationException::invalidAssembly(
                $hostRoot,
                '装配机制已启用，但当前启动入口未先完成代次校验；请用仓库自带的 start.php 或 webman 启动',
            );
        }
    }

    /** @param list<string> $excludeNames 不装载的配置文件基名 */
    public static function mount(AssemblySnapshot $snapshot, array $excludeNames = []): void
    {
        $mounted = self::snapshot();
        if ($mounted !== null && $mounted !== $snapshot) {
            throw KernelLocationException::invalidAssembly(
                $snapshot->activeRoot,
                '同一次启动禁止切换装配代次',
            );
        }
        AssemblyFileStream::register();
        self::clear();
        self::$config = [self::SNAPSHOT_KEY => $snapshot];
        foreach ($snapshot->configRoots as $configRoot => $prefix) {
            self::$loaded = false;
            self::$configPath = self::streamConfigRoot($snapshot, $configRoot) ?? '';
            $tree = self::readTree($snapshot, $configRoot, $excludeNames);
            foreach ($prefix === null ? [] : array_reverse(explode('.', $prefix)) as $segment) {
                $tree = [$segment => $tree];
            }
            self::$config = array_replace_recursive(self::$config, $tree);
            self::formatConfig();
        }
        self::$configPath = '';
        self::$loaded = true;
        self::$flatCache = [];
        self::assertBootEntries($snapshot);
        self::preloadGeneratedClasses($snapshot);
    }

    /** 只执行快照内存中的这一个文件；返回值不是数组时得到原值。 */
    public static function readFile(string $file): mixed
    {
        $snapshot = self::snapshot();
        if ($snapshot === null || !$snapshot->hasFile($file) || $snapshot->content($file) === null) {
            throw KernelLocationException::invalidAssembly($file, '已登记文件不可加载');
        }
        AssemblyFileStream::register();

        return require AssemblyFileStream::uriFor($file);
    }

    /** 装配模式下 Config::get 装载期惰性读取也落到快照内存流。 */
    private static function streamConfigRoot(AssemblySnapshot $snapshot, string $configRoot): ?string
    {
        foreach ($snapshot->files as $relative => $file) {
            if (!str_starts_with($relative, $configRoot . '/') || !str_ends_with($relative, '.php')) {
                continue;
            }
            $inside = substr($relative, strlen($configRoot) + 1);
            $root = substr($file, 0, -strlen($inside));

            return AssemblyFileStream::uriFor(rtrim($root, '/'));
        }

        return null;
    }

    /**
     * @param list<string> $excludeNames
     * @return array<array-key, mixed>
     */
    private static function readTree(AssemblySnapshot $snapshot, string $configRoot, array $excludeNames): array
    {
        $files = $snapshot->configFiles($configRoot);
        $tree = [];
        foreach ($files as $path => $file) {
            $sections = explode('/', $path);
            $name = $sections[count($sections) - 1];
            $app = implode('/', [...array_slice($sections, 0, -1), 'app']);
            // 带点的基名无法用 config() 取值，例如只供 route.php 引用的 route.generated.php。
            if (in_array($name, $excludeNames, true) || str_contains($name, '.') || !isset($files[$app])) {
                continue;
            }
            if (count($sections) > 1) {
                $appConfig = self::readFile($files[$app]);
                if (!is_array($appConfig) || !(bool) ($appConfig['enable'] ?? false)) {
                    continue;
                }
            }
            $value = self::readFile($file);
            if (!is_array($value) && !is_object($value)) {
                throw KernelLocationException::invalidAssembly($file, '配置文件必须返回数组');
            }
            foreach (array_reverse($sections) as $section) {
                $value = [$section => $value];
            }
            $tree = array_replace_recursive($tree, $value);
        }

        return $tree;
    }

    /**
     * 预加载快照冻结的契约生成类（权限、错误码、MCP 工具、插件调用器），
     * 防止磁盘后续升级到新代次后，旧主进程补建/重载的 Worker 从磁盘 autoload 到新代次类导致混代。
     */
    private static function preloadGeneratedClasses(AssemblySnapshot $snapshot): void
    {
        $generated = [
            'plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php' => \Sandadmin\Contract\Generated\PluginHttpInvoker::class,
            'plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php' => \Sandadmin\Contract\Generated\PermissionRegistry::class,
            'plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php' => \Sandadmin\Contract\Generated\McpToolRegistry::class,
            'plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php' => \Sandadmin\Contract\Generated\ErrorCodeRegistry::class,
        ];
        foreach ($generated as $relative => $class) {
            $file = $snapshot->files[$relative] ?? null;
            if (!is_string($file) || class_exists($class, false)) {
                continue;
            }
            if ($snapshot->content($file) !== null) {
                require_once AssemblyFileStream::uriFor($file);
            }
        }
    }

    /** 自动加载文件与启动回调类都必须来自已登记文件，任何一个执行之前先全部核对。 */
    private static function assertBootEntries(AssemblySnapshot $snapshot): void
    {
        foreach (self::bootEntries(['autoload', 'files']) as $file) {
            if (!$snapshot->hasFile($file)) {
                throw KernelLocationException::invalidAssembly($file, '自动加载文件未登记进装配代次');
            }
        }
        foreach (self::bootEntries(['bootstrap']) as $class) {
            $file = self::classFile($class);
            if ($file === null || !$snapshot->hasFile($file)) {
                throw KernelLocationException::invalidAssembly($class, '启动回调类文件未登记进装配代次');
            }
            if (!class_exists($class, false)) {
                self::readFile($file);
            }
            if (!class_exists($class, false)) {
                throw KernelLocationException::invalidAssembly($class, '启动回调类文件未声明对应类');
            }
        }
    }

    /**
     * 收集宿主、插件与 config/plugin 下各项目的同名启动项。
     *
     * @param non-empty-list<string> $keys
     * @return list<string>
     */
    private static function bootEntries(array $keys): array
    {
        $lists = [self::pick(self::$config, $keys)];
        $plugins = self::pick(self::$config, ['plugin']);
        foreach ($plugins as $projects) {
            $lists[] = self::pick($projects, $keys);
            foreach (is_array($projects) ? $projects : [] as $project) {
                $lists[] = self::pick($project, $keys);
            }
        }
        $entries = [];
        foreach (array_merge(...$lists) as $entry) {
            if (!is_string($entry)) {
                throw KernelLocationException::invalidAssembly(implode('.', $keys), '启动项必须是字符串');
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @param non-empty-list<string> $keys
     * @return list<mixed>
     */
    private static function pick(mixed $config, array $keys): array
    {
        $value = $config;
        foreach ($keys as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return is_array($value) ? array_values($value) : [];
    }

    private static function classFile(string $class): ?string
    {
        if (class_exists($class, false)) {
            $file = (new \ReflectionClass($class))->getFileName();

            return is_string($file) ? self::realFile($file) : null;
        }
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);
            if (is_string($file)) {
                return self::realFile($file);
            }
        }

        return null;
    }

    /** Composer optimized autoload 会保留 vendor/composer/../ 形式；快照键统一用真实路径。 */
    private static function realFile(string $file): string
    {
        $real = realpath($file);

        return str_replace('\\', '/', is_string($real) ? $real : $file);
    }
}
