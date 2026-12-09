<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleHook;
use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PluginPackageManifest;

/**
 * 生命周期钩子装配器。zip 只能在验签后传入；装配器先把载荷按包检查口径
 * 隔离展开，再做类名到 PHP 文件的有界映射和 require，实例必须实现
 * PluginLifecycleHook，否则拒绝本次动作。展开的相对路径保留到钩子结束，
 * 钩子里的 __DIR__ 同目录文件与卸载后的惰性类加载都指向稳定副本。
 */
final class LifecycleHookLoader
{
    private const MAX_HOOK_FILE_BYTES = 262144;

    private const MAX_SCAN_BYTES = 33554432;

    /** @var list<\Closure(string): void> */
    private array $loaders = [];

    /** @var list<string> */
    private array $temporaryDirs = [];

    /** @param array<string, string> $hooks */
    public function registerZip(
        string $zipFile,
        string $payload,
        PluginPackageManifest $manifest,
        array $hooks,
        PluginLifecycleAction $action,
        string $orgKey,
        string $app,
        PluginHookDispatcher $dispatcher,
    ): void {
        $class = $hooks[$action->value] ?? null;
        if (!is_string($class) || $class === '') {
            return;
        }
        $temporary = $this->makeTemporaryDir();
        $root = $temporary . '/payload';
        PackageArchive::unpack($zipFile, $payload, $root, $manifest);
        $entries = self::entriesInDirectory($root);
        if (!isset($entries[$class])) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_class_missing_package_prefix') . $class);
        }

        $loader = static function (string $requested) use ($entries): void {
            $file = $entries[$requested] ?? null;
            if (is_string($file) && is_file($file)) {
                require_once $file;
            }
        };
        spl_autoload_register($loader);
        $this->loaders[] = $loader;
        $this->registerClass($class, $orgKey, $app, $dispatcher);
    }

    /** @param array<string, string> $hooks */
    public function registerDirectory(
        string $directory,
        array $hooks,
        PluginLifecycleAction $action,
        string $orgKey,
        string $app,
        PluginHookDispatcher $dispatcher,
    ): void {
        $class = $hooks[$action->value] ?? null;
        if (!is_string($class) || $class === '') {
            return;
        }
        $root = realpath($directory);
        if (!is_string($root) || !is_dir($root)) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_installed_read_failed'));
        }
        $staged = $this->stageDirectory($root);
        $entries = self::entriesInDirectory($staged);
        if (!isset($entries[$class])) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_class_missing_installed_prefix') . $class);
        }
        $loader = static function (string $requested) use ($entries): void {
            $file = $entries[$requested] ?? null;
            if (is_string($file) && is_file($file)) {
                require_once $file;
            }
        };
        spl_autoload_register($loader);
        $this->loaders[] = $loader;
        $this->registerClass($class, $orgKey, $app, $dispatcher);
    }

    public function close(): void
    {
        foreach ($this->loaders as $loader) {
            spl_autoload_unregister($loader);
        }
        $this->loaders = [];
        foreach ($this->temporaryDirs as $directory) {
            try {
                SafeFs::removeTreeGuarded($directory, [sys_get_temp_dir()]);
            } catch (\Throwable $error) {
                error_log('插件生命周期钩子临时目录清理失败：' . $error->getMessage());
            }
        }
        $this->temporaryDirs = [];
    }

    private function makeTemporaryDir(): string
    {
        $temporary = sys_get_temp_dir() . '/sand-plugin-hooks-' . bin2hex(random_bytes(6));
        if (!mkdir($temporary, 0700, true) && !is_dir($temporary)) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_temp_dir_create_failed'));
        }
        $this->temporaryDirs[] = $temporary;

        return $temporary;
    }

    /** 卸载前把插件树复制到稳定副本，after 钩子执行期间不再依赖原目录。 */
    private function stageDirectory(string $source): string
    {
        $temporary = $this->makeTemporaryDir();
        $target = $temporary . '/payload';
        if (!mkdir($target, 0700, true) && !is_dir($target)) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_temp_dir_create_failed'));
        }
        $totalBytes = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            $relative = substr($path, strlen($source) + 1);
            $destination = $target . '/' . $relative;
            if ($item->isLink()) {
                throw new \RuntimeException(ErrorText::detail('lifecycle_hook_installed_read_failed'));
            }
            if ($item->isDir()) {
                if (!mkdir($destination, 0700, true) && !is_dir($destination)) {
                    throw new \RuntimeException(ErrorText::detail('lifecycle_hook_temp_dir_create_failed'));
                }
                continue;
            }
            if (!$item->isFile()) {
                throw new \RuntimeException(ErrorText::detail('lifecycle_hook_installed_read_failed'));
            }
            $size = $item->getSize();
            if (!is_int($size) || $size < 0 || $totalBytes + $size > PackageArchive::MAX_TOTAL_BYTES) {
                throw new \RuntimeException(ErrorText::detail('lifecycle_hook_installed_read_failed'));
            }
            $parent = dirname($destination);
            if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                throw new \RuntimeException(ErrorText::detail('lifecycle_hook_temp_dir_create_failed'));
            }
            if (!copy($path, $destination)) {
                throw new \RuntimeException(ErrorText::detail('lifecycle_hook_installed_read_failed'));
            }
            $totalBytes += $size;
            $mode = fileperms($path);
            if (is_int($mode)) {
                chmod($destination, $mode & 0777);
            }
        }

        return $target;
    }

    /** @return array<string, string> */
    private static function entriesInDirectory(string $root): array
    {
        $entries = [];
        $scanned = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile() || $item->isLink() || strtolower($item->getExtension()) !== 'php') {
                continue;
            }
            $size = $item->getSize();
            if (!is_int($size) || $size <= 0 || $size > self::MAX_HOOK_FILE_BYTES || $scanned + $size > self::MAX_SCAN_BYTES) {
                continue;
            }
            $code = file_get_contents($item->getPathname());
            if (!is_string($code)) {
                continue;
            }
            $scanned += strlen($code);
            foreach (self::classesIn($code) as $className) {
                $entries[$className] = $item->getPathname();
            }
        }

        return $entries;
    }

    private function registerClass(string $class, string $orgKey, string $app, PluginHookDispatcher $dispatcher): void
    {
        if (!class_exists($class)) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_class_load_failed_prefix') . $class);
        }
        $hook = new $class();
        if (!$hook instanceof PluginLifecycleHook) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_contract_missing_prefix') . $class);
        }
        $dispatcher->register($orgKey, $app, $hook);
    }

    /** @return list<string> */
    private static function classesIn(string $code): array
    {
        if (preg_match('/^\s*namespace\s+([^;]+);/mi', $code, $namespaceMatch) !== 1) {
            return [];
        }
        $namespace = trim($namespaceMatch[1]);
        preg_match_all('/\b(?:final\s+|abstract\s+|readonly\s+)*class\s+([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)/i', $code, $matches);
        $classes = [];
        foreach ($matches[1] as $name) {
            $classes[] = $namespace . '\\' . $name;
        }

        return $classes;
    }
}
