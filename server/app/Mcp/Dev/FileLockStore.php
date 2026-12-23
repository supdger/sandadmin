<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 共享生成物与迁移命名空间的本地文件锁存取。 */
final class FileLockStore
{
    public function __construct(private readonly string $lockDirectory)
    {
    }

    /** @throws WriteGuardException */
    public function acquire(string $lockName): FileLock
    {
        $normalized = preg_replace('/[^A-Za-z0-9_.:-]+/', '_', $lockName);
        if (!is_string($normalized) || $normalized === '') {
            throw new WriteGuardException('WRITE_LOCK_UNAVAILABLE', '文件锁名称非法');
        }

        return FileLock::acquire(rtrim($this->lockDirectory, '/') . '/' . hash('sha256', $normalized) . '.lock');
    }
}
