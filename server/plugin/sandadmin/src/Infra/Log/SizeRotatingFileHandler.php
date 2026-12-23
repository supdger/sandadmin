<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Log;

use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;

/**
 * 带单文件字节上限的按天滚动文件日志。
 *
 * Monolog 原生 RotatingFileHandler 只按日期切分，异常刷屏时单个日期文件没有上限。
 * 本处理器在写入前检查当前文件大小，超过 maxBytes 就把当前文件改成同日期序号归档，
 * 并只保留 maxFiles 个最新滚动文件（含当天活动文件）。低输出时仍是一天一个文件；
 * 高输出时容量安全阀优先保证磁盘占用有界。
 *
 * @phpstan-import-type FormattedRecord from \Monolog\Handler\AbstractProcessingHandler
 */
final class SizeRotatingFileHandler extends RotatingFileHandler
{
    private const MIN_MAX_BYTES = 65536;

    private readonly int $maxBytes;

    /** @var resource|null */
    private $rotationLock = null;

    private int $rotationLockDepth = 0;

    /** @phpstan-param 100|200|250|300|400|500|550|600 $level */
    public function __construct(
        string $filename,
        int $maxFiles,
        int $level,
        int $maxBytes,
        bool $bubble = true,
        ?int $filePermission = null,
        bool $useLocking = true,
    ) {
        if ($maxFiles < 1) {
            throw new \InvalidArgumentException('滚动日志保留份数必须大于 0');
        }
        if ($maxBytes < self::MIN_MAX_BYTES) {
            throw new \InvalidArgumentException('滚动日志单文件上限不能小于 64 KiB');
        }
        $this->maxBytes = $maxBytes;
        parent::__construct($filename, $maxFiles, $level, $bubble, $filePermission, $useLocking);
    }

    /**
     * @phpstan-param FormattedRecord $record
     */
    protected function write(array $record): void
    {
        $formatted = $record['formatted'] ?? '';
        $formatted = is_scalar($formatted) ? (string) $formatted : '';
        if (strlen($formatted) > $this->maxBytes) {
            // 单条异常巨型日志也不能越过硬上限；截断只影响该条日志，不影响应用请求。
            $formatted = substr($formatted, 0, $this->maxBytes - 1) . "\n";
            $record['formatted'] = $formatted;
        }
        if (!$this->acquireRotationLock()) {
            parent::write($record);

            return;
        }
        try {
            $this->closeStaleStream();
            $this->rotateWhenOversized(strlen($formatted));
            parent::write($record);
        } finally {
            $this->releaseRotationLock();
        }
    }

    protected function rotate(): void
    {
        parent::rotate();
        $this->pruneOverflowFiles();
    }

    /** @return resource|null */
    private function rotationLockResource()
    {
        if (is_resource($this->rotationLock)) {
            return $this->rotationLock;
        }
        $lock = @fopen($this->filename . '.rotate.lock', 'c');
        if (is_resource($lock)) {
            $this->rotationLock = $lock;
        }

        return $this->rotationLock;
    }

    private function acquireRotationLock(): bool
    {
        if ($this->rotationLockDepth > 0) {
            ++$this->rotationLockDepth;

            return true;
        }
        $lock = $this->rotationLockResource();
        if (!is_resource($lock) || !flock($lock, LOCK_EX)) {
            return false;
        }
        $this->rotationLockDepth = 1;

        return true;
    }

    private function releaseRotationLock(): void
    {
        --$this->rotationLockDepth;
        if ($this->rotationLockDepth === 0 && is_resource($this->rotationLock)) {
            flock($this->rotationLock, LOCK_UN);
        }
    }

    private function closeStaleStream(): void
    {
        if (!is_resource($this->stream) || $this->url === null) {
            return;
        }
        $pathStat = @stat($this->url);
        $streamStat = fstat($this->stream);
        if ($pathStat === false || $streamStat === false
            || $pathStat['dev'] !== $streamStat['dev']
            || $pathStat['ino'] !== $streamStat['ino']
        ) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    /** 调用方必须已持有 rotationLock；锁同时保护写流替换、归档改名和容量清理。 */
    private function rotateWhenOversized(int $incomingBytes): void
    {
        $current = $this->url;
        if ($current === null) {
            return;
        }
        clearstatcache(true, $current);
        $size = is_file($current) ? filesize($current) : 0;
        if (!is_int($size) || $size + $incomingBytes <= $this->maxBytes) {
            return;
        }
        if (is_resource($this->stream)) {
            fclose($this->stream);
            $this->stream = null;
        }
        $archive = $this->nextArchivePath($current);
        if (@rename($current, $archive)) {
            $this->pruneOverflowFiles();
        }
    }

    private function nextArchivePath(string $current): string
    {
        $info = pathinfo($current);
        $directory = $info['dirname'] ?? '.';
        $name = $info['filename'];
        $extension = $info['extension'] ?? 'log';
        $next = 1;
        foreach (glob($directory . '/' . $name . '.*.' . $extension) ?: [] as $file) {
            if (preg_match('/\.(\d{6})\.' . preg_quote($extension, '/') . '$/', $file, $match) === 1) {
                $next = max($next, ((int) $match[1]) + 1);
            }
        }

        return sprintf('%s/%s.%06d.%s', $directory, $name, $next, $extension);
    }

    private function pruneOverflowFiles(): void
    {
        $info = pathinfo($this->filename);
        $directory = $info['dirname'] ?? '.';
        $base = preg_quote($info['filename'], '/');
        $extension = preg_quote($info['extension'] ?? 'log', '/');
        if ($base === '') {
            return;
        }
        $files = glob($directory . '/' . $base . '-*.' . $extension);
        if (!is_array($files)) {
            return;
        }
        $realDirectory = realpath($directory);
        if (!is_string($realDirectory)) {
            return;
        }
        $current = $this->url;
        $candidates = [];
        foreach ($files as $file) {
            if ($file === $current || is_link($file) || !is_file($file)) {
                continue;
            }
            $resolved = realpath($file);
            if (!is_string($resolved) || !str_starts_with($resolved, $realDirectory . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $mtime = filemtime($file);
            $candidates[] = ['path' => $file, 'mtime' => is_int($mtime) ? $mtime : 0];
        }
        usort(
            $candidates,
            static function (array $left, array $right): int {
                if ($left['mtime'] !== $right['mtime']) {
                    return $right['mtime'] <=> $left['mtime'];
                }

                return strcmp($right['path'], $left['path']);
            },
        );
        // maxFiles 含当前活动文件；超出部分从最旧文件开始删除。
        foreach (array_slice($candidates, max(0, $this->maxFiles - 1)) as $row) {
            @unlink($row['path']);
        }
    }
}
