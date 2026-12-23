<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** flock 独占锁的持有句柄；对象销毁时 PHP 自动关闭文件并释放锁。 */
final class FileLock
{
    private function __construct(private readonly \SplFileObject $handle)
    {
    }

    /** @throws WriteGuardException */
    public static function acquire(string $lockFile): self
    {
        $directory = dirname($lockFile);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new WriteGuardException('WRITE_LOCK_UNAVAILABLE', '无法创建文件锁目录', ['path' => $lockFile]);
        }
        $handle = new \SplFileObject($lockFile, 'c+b');
        if (!$handle->flock(LOCK_EX | LOCK_NB)) {
            throw new WriteGuardException('WRITE_LOCK_BUSY', '目标文件正被另一个写入执行占用', ['path' => $lockFile]);
        }

        return new self($handle);
    }

    public function release(): void
    {
        $this->handle->flock(LOCK_UN);
    }
}
