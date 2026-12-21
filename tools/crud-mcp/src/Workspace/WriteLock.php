<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Workspace;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 基于 flock(LOCK_EX | LOCK_NB) 的独占文件写锁，防止并发事务冲突。
 */
final class WriteLock
{
    /** @var resource|null */
    private mixed $handle = null;

    public function __construct(
        private readonly string $lockFile,
    ) {
    }

    public function __destruct()
    {
        $this->release();
    }

    public function acquire(string $ownerId): void
    {
        if ($this->handle !== null) {
            return;
        }

        $dir = dirname($this->lockFile);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new CrudMcpException(
                ErrorCode::WORKSPACE_LOCK_CONFLICT,
                '无法创建写锁目录',
                ['lock_file' => $this->lockFile],
            );
        }

        $handle = @fopen($this->lockFile, 'c+');
        if ($handle === false) {
            throw new CrudMcpException(
                ErrorCode::WORKSPACE_LOCK_CONFLICT,
                '无法打开写锁文件',
                ['lock_file' => $this->lockFile],
            );
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            $holder = @file_get_contents($this->lockFile);
            fclose($handle);
            throw new CrudMcpException(
                ErrorCode::WORKSPACE_LOCK_CONFLICT,
                '工作区写锁已被其他执行者占用',
                [
                    'lock_file' => $this->lockFile,
                    'holder' => is_string($holder) ? trim($holder) : '',
                ],
            );
        }

        ftruncate($handle, 0);
        rewind($handle);
        $meta = json_encode([
            'owner' => $ownerId,
            'pid' => getmypid(),
            'acquire_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (is_string($meta)) {
            fwrite($handle, $meta . "\n");
            fflush($handle);
        }

        $this->handle = $handle;
    }

    public function isHeld(): bool
    {
        return $this->handle !== null;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        $handle = $this->handle;
        $this->handle = null;
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }
}
