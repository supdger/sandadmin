<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleHook;

/**
 * 生命周期钩子装配器。zip 只能在验签后传入；装配器只做类名到 PHP 文件的
 * 有界映射和 require，实例必须实现 PluginLifecycleHook，否则拒绝本次动作。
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
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_package_read_failed'));
        }
        $entries = [];
        $scanned = 0;
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                $stat = $zip->statIndex($index);
                if (!is_string($name) || !str_starts_with($name, $payload) || !str_ends_with(strtolower($name), '.php') || !is_array($stat)) {
                    continue;
                }
                $size = $stat['size'];
                if ($size <= 0 || $size > self::MAX_HOOK_FILE_BYTES || $scanned + $size > self::MAX_SCAN_BYTES) {
                    continue;
                }
                $code = $zip->getFromIndex($index);
                if (!is_string($code)) {
                    continue;
                }
                $scanned += strlen($code);
                foreach (self::classesIn($code) as $className) {
                    $entries[$className] = $name;
                }
            }
        } finally {
            $zip->close();
        }
        if (!isset($entries[$class])) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_class_missing_package_prefix') . $class);
        }

        $temporary = sys_get_temp_dir() . '/sand-plugin-hooks-' . bin2hex(random_bytes(6));
        if (!mkdir($temporary, 0700, true) && !is_dir($temporary)) {
            throw new \RuntimeException(ErrorText::detail('lifecycle_hook_temp_dir_create_failed'));
        }
        $this->temporaryDirs[] = $temporary;
        $loader = static function (string $requested) use ($entries, $zipFile, $temporary): void {
            $entry = $entries[$requested] ?? null;
            if (!is_string($entry)) {
                return;
            }
            $zip = new \ZipArchive();
            if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
                return;
            }
            try {
                $code = $zip->getFromName($entry);
            } finally {
                $zip->close();
            }
            if (!is_string($code)) {
                return;
            }
            $file = $temporary . '/' . hash('sha256', $requested) . '.php';
            if (!is_file($file) && file_put_contents($file, $code, LOCK_EX) === false) {
                return;
            }
            require_once $file;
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
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
        $this->temporaryDirs = [];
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
