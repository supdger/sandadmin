<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\File\SafeFs;

/**
 * 插件文件目录、journal 与账本状态变更的跨进程互斥锁。
 * 锁文件固定在同一个 work-dir，卸载与恢复共用一把锁；进程退出时
 * 操作系统自动释放 flock，不把锁文件本身当作有效状态。
 */
final class PackageLifecycleLock
{
    /** @var resource */
    private $handle;

    private bool $released = false;

    /** @param resource $handle */
    private function __construct(mixed $handle)
    {
        if (!is_resource($handle)) {
            throw new \InvalidArgumentException(PackageText::message('lifecycle_lock_handle_invalid'));
        }
        $this->handle = $handle;
    }

    public static function acquire(string $workDir): self
    {
        $root = SafeFs::open($workDir)->root();
        $file = $root . '/.lifecycle.lock';
        $handle = fopen($file, 'c');
        if ($handle === false) {
            throw new \RuntimeException(PackageText::message('lifecycle_lock_open_failed', ['file' => $file]));
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            throw new \RuntimeException(PackageText::message('lifecycle_lock_acquire_failed', ['file' => $file]));
        }
        @chmod($file, 0600);

        return new self($handle);
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->released = true;
    }
}
