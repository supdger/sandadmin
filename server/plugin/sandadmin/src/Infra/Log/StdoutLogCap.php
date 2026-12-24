<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Log;

/**
 * Workerman stdout 文件容量修剪器。
 *
 * Workerman 在守护进程模式直接把 stdout 追加到文件，框架本身没有大小上限；
 * 这里按 copytruncate 等价方式保留后半段并截断原文件。读取和回写都按固定块
 * 大小进行，不能因为单行日志异常巨大而在一次 fread/fgets/fwrite 中吃入无界数据。
 * 修剪完成后再核验文件字节数；并发 writer 在修剪窗口内继续写入时，最后会用硬截断
 * 把容量阀重新压回上限。极端刷屏下丢失被剪掉的 stdout 是容量安全阀的预期代价。
 */
final class StdoutLogCap
{
    private const IO_CHUNK_BYTES = 1048576;

    public static function trimIfOversized(string $path, int $maxBytes): bool
    {
        if ($maxBytes < 1024 || $path === '' || str_contains($path, "\0")) {
            return false;
        }
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : 0;
        if (!is_int($size) || $size <= $maxBytes) {
            return false;
        }

        $lockPath = $path . '.cap.lock';
        $lock = @fopen($lockPath, 'c');
        if (!is_resource($lock)) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return false;
            }
            try {
                $source = @fopen($path, 'c+');
                if (!is_resource($source)) {
                    return false;
                }
                try {
                    $stat = fstat($source);
                    $currentSize = $stat === false ? 0 : $stat['size'];
                    if ($currentSize <= $maxBytes) {
                        return false;
                    }
                    $keepBytes = intdiv($maxBytes, 2);
                    $start = max(0, $currentSize - $keepBytes);
                    if (fseek($source, $start) !== 0) {
                        return false;
                    }
                    $tail = self::readChunked($source, $keepBytes);
                    if ($tail === null) {
                        return false;
                    }
                    // 优先丢弃第一行残片；若保留段里没有换行，就原样保留这段残片，
                    // 不能因为修剪把 stdout 清零。
                    $firstNewline = strpos($tail, "\n");
                    if ($firstNewline !== false) {
                        $withoutFirstFragment = substr($tail, $firstNewline + 1);
                        if ($withoutFirstFragment !== '') {
                            $tail = $withoutFirstFragment;
                        }
                    }
                    rewind($source);
                    if (!ftruncate($source, 0)) {
                        return false;
                    }
                    if (!self::writeChunked($source, $tail)) {
                        return false;
                    }
                    fflush($source);

                    $finalSize = self::fileSizeOfStream($source);
                    if ($finalSize > $maxBytes) {
                        // stdout writer 不接受这把修剪锁；并发写入穿过修剪窗口时，
                        // 容量保护优先于保留尾部内容，立即压回硬上限。
                        if (!ftruncate($source, $maxBytes)) {
                            return false;
                        }
                        fflush($source);
                        $finalSize = self::fileSizeOfStream($source);
                    }

                    return $finalSize <= $maxBytes;
                } finally {
                    fclose($source);
                }
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param resource $stream
     */
    private static function readChunked($stream, int $maxBytes): ?string
    {
        $result = '';
        $remaining = $maxBytes;
        while ($remaining > 0 && !feof($stream)) {
            $chunk = fread($stream, min(self::IO_CHUNK_BYTES, $remaining));
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                break;
            }
            $result .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $result;
    }

    /**
     * @param resource $stream
     */
    private static function writeChunked($stream, string $bytes): bool
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $chunk = substr($bytes, $offset, self::IO_CHUNK_BYTES);
            $written = fwrite($stream, $chunk);
            if ($written === false || $written === 0) {
                return false;
            }
            $offset += $written;
        }

        return true;
    }

    /**
     * @param resource $stream
     */
    private static function fileSizeOfStream($stream): int
    {
        $stat = fstat($stream);

        return $stat === false ? 0 : $stat['size'];
    }
}
