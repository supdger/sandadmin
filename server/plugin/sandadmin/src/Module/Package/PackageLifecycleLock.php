<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件文件目录、journal 与账本状态变更的跨进程互斥锁。
 * work-dir 锁保护本目录里的 journal；插件根旁边的目标锁把同一 plugin-dir 的
 * 不同 work-dir 也串行起来。进程退出时操作系统自动释放 flock，锁文件本身不是有效状态。
 */
final class PackageLifecycleLock
{
    /** @var list<resource> */
    private array $handles;

    private bool $released = false;

    /** @param list<resource> $handles */
    private function __construct(array $handles)
    {
        foreach ($handles as $handle) {
            if (!is_resource($handle)) {
                throw new \InvalidArgumentException(PackageText::message('lifecycle_lock_handle_invalid'));
            }
        }
        $this->handles = $handles;
    }

    public static function acquire(string $workDir, ?string $pluginDir = null): self
    {
        $handles = [];
        try {
            if ($pluginDir !== null) {
                // 首次安装的多层 plugin-dir 尚不存在：装/升/卸本就负责建它，
                // 这里先递归补齐，否则锁解析因父目录缺失永远失败
                if (!is_dir($pluginDir)) {
                    if (!mkdir($pluginDir, 0755, true) && !is_dir($pluginDir)) {
                        throw new \RuntimeException(PackageText::message('lifecycle_lock_open_failed', ['file' => $pluginDir]));
                    }
                    // mkdir 受 umask 收缩（0077 会变 0700），服务账号将读不了插件：
                    // 与 ensurePluginDir 同口径显式 chmod
                    chmod($pluginDir, 0755);
                }
                $handles[] = self::acquireHandle(self::targetLockFile($pluginDir));
            }
            $handles[] = self::acquireHandle(SafeFs::open($workDir)->root() . '/.lifecycle.lock');
        } catch (\Throwable $error) {
            while ($handles !== []) {
                $handle = array_pop($handles);
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            throw $error;
        }

        return new self($handles);
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        while ($this->handles !== []) {
            $handle = array_pop($this->handles);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $this->released = true;
    }

    /** @return resource */
    private static function acquireHandle(string $file): mixed
    {
        $handle = fopen($file, 'c');
        if ($handle === false) {
            throw new \RuntimeException(PackageText::message('lifecycle_lock_open_failed', ['file' => $file]));
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            throw new \RuntimeException(PackageText::message('lifecycle_lock_acquire_failed', ['file' => $file]));
        }
        @chmod($file, 0600);

        return $handle;
    }

    /**
     * 目标锁固定放在插件根旁边的隐藏文件：不同 work-dir 只要指向同一真实插件根，
     * 就解析到同一路径。插件根已存在时用 realpath 吸收符号链接写法差异。
     */
    private static function targetLockFile(string $pluginDir): string
    {
        $trimmed = rtrim($pluginDir, '/');
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            throw new \RuntimeException(PackageText::message('lifecycle_lock_open_failed', ['file' => $pluginDir]));
        }
        $resolved = realpath($trimmed);
        if (is_string($resolved) && is_dir($resolved)) {
            $target = $resolved;
        } else {
            $parent = realpath(dirname($trimmed));
            if (!is_string($parent)) {
                $parent = dirname($trimmed);
            }
            $target = $parent . '/' . basename($trimmed);
        }
        $parentPath = dirname($target);
        if (!is_dir($parentPath)) {
            throw new \RuntimeException(PackageText::message('lifecycle_lock_open_failed', ['file' => $target]));
        }
        $parentRoot = SafeFs::open($parentPath)->root();

        return $parentRoot . '/.' . basename($target) . '.lifecycle.lock';
    }
}
