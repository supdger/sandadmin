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
        $handle = self::openHandle($lockFile);
        if (!$handle->flock(LOCK_EX | LOCK_NB)) {
            throw new WriteGuardException('WRITE_LOCK_BUSY', '目标文件正被另一个写入执行占用', ['path' => $lockFile]);
        }

        return new self($handle);
    }

    /**
     * 等待跨进程串行锁；只在短暂争用时等待，异常占用仍 fail-closed。
     *
     * @throws WriteGuardException
     */
    public static function acquireWaiting(string $lockFile, float $timeoutSeconds = 10.0): self
    {
        $handle = self::openHandle($lockFile);
        $deadline = microtime(true) + $timeoutSeconds;
        while (!$handle->flock(LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                throw new WriteGuardException('WRITE_LOCK_BUSY', '共享写入锁等待超时，写入已中止', ['path' => $lockFile]);
            }
            usleep(10000);
        }

        return new self($handle);
    }

    /** @throws WriteGuardException */
    private static function openHandle(string $lockFile): \SplFileObject
    {
        $directory = dirname($lockFile);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new WriteGuardException('WRITE_LOCK_UNAVAILABLE', '无法创建文件锁目录', ['path' => $lockFile]);
        }

        return new \SplFileObject($lockFile, 'c+b');
    }

    public function release(): void
    {
        $this->handle->flock(LOCK_UN);
    }
}
