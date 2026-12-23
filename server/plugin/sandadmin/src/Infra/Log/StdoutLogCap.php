<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Log;

/**
 * Workerman stdout 文件容量修剪器。
 *
 * Workerman 在守护进程模式直接把 stdout 追加到文件，框架本身没有大小上限；
 * 这里按 copytruncate 等价方式保留后半段并截断原文件。它只修剪日志文件，
 * 不拦截、不阻塞应用或数据库写入；极端刷屏下丢了被剪掉的 stdout 是容量安全阀的预期代价。
 */
final class StdoutLogCap
{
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
                    if (fseek($source, -$keepBytes, SEEK_END) !== 0) {
                        return false;
                    }
                    // 优先丢弃第一行残片；若后半段不足一行，则保留这段残片，
                    // 不能因为修剪把 stdout 清零。
                    $firstFragment = fgets($source);
                    if ($firstFragment === false && !feof($source)) {
                        return false;
                    }
                    $tail = stream_get_contents($source);
                    if (!is_string($tail)) {
                        return false;
                    }
                    if ($tail === '' && is_string($firstFragment)) {
                        $tail = $firstFragment;
                    }
                    rewind($source);
                    if (!ftruncate($source, 0)) {
                        return false;
                    }
                    if ($tail !== '' && fwrite($source, $tail) === false) {
                        return false;
                    }
                    fflush($source);

                    return true;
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
}
