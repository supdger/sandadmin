<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 插件上传包流式隔离入库。
 * Web 进程只做体积/总空间/魔数头检查与流式落盘至不可执行隔离目录，
 * 不一次性读入整个安装包到 PHP 内存，也不在 Web 进程解包或执行包内代码。
 */
final class PackageQuarantine
{
    public const DEFAULT_MAX_BYTES = 67_108_864;

    public const DEFAULT_QUOTA_BYTES = 268_435_456;

    private const CHUNK_BYTES = 65_536;

    private const ZIP_MAGIC = "PK\x03\x04";

    public function __construct(
        private readonly string $quarantineDir,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        private readonly int $quotaBytes = self::DEFAULT_QUOTA_BYTES,
    ) {
    }

    /**
     * 流式读取本地临时上传文件并写入隔离目录。
     *
     * @return array{ok: true, path: string, sha256: string, size_bytes: int, original_name: string}|array{ok: false, status: int, code: string, message: string}
     */
    public function ingestFile(string $fileName, string $sourcePath): array
    {
        $rejected = self::checkFileName($fileName);
        if ($rejected !== null) {
            return $rejected;
        }
        if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            return self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
            return self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        try {
            return $this->ingestStream($fileName, $stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * 流式读取字节流并写入不可执行隔离目录。
     *
     * @param resource $stream
     *
     * @return array{ok: true, path: string, sha256: string, size_bytes: int, original_name: string}|array{ok: false, status: int, code: string, message: string}
     */
    public function ingestStream(string $fileName, mixed $stream): array
    {
        $rejected = self::checkFileName($fileName);
        if ($rejected !== null) {
            return $rejected;
        }
        if (!is_resource($stream)) {
            return self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        if (!$this->ensureDir()) {
            return self::fail(500, ErrorCodeRegistry::INTERNAL_ERROR);
        }
        $lockPath = rtrim($this->quarantineDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'quota.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return self::fail(500, ErrorCodeRegistry::INTERNAL_ERROR);
        }
        try {
            return $this->ingestStreamLocked($fileName, $stream);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * 在配额锁内测量、预留并落盘；并发上传不能先各自测余量再同时超限写入。
     *
     * @param resource $stream
     *
     * @return array{ok: true, path: string, sha256: string, size_bytes: int, original_name: string}|array{ok: false, status: int, code: string, message: string}
     */
    private function ingestStreamLocked(string $fileName, mixed $stream): array
    {
        $usedBytes = $this->usedQuotaBytes();
        if ($usedBytes >= $this->quotaBytes) {
            return self::fail(413, ErrorCodeRegistry::FILE_TOO_LARGE);
        }

        $targetPath = rtrim($this->quarantineDir, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'pkg-' . bin2hex(random_bytes(16)) . '.zip.quarantine';
        $dest = fopen($targetPath, 'wb');
        if ($dest === false) {
            return self::fail(500, ErrorCodeRegistry::INTERNAL_ERROR);
        }

        $hasher = hash_init('sha256');
        $totalBytes = 0;
        $headerBytes = '';
        $failed = null;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK_BYTES);
                if (!is_string($chunk)) {
                    $failed = self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
                    break;
                }
                if ($chunk === '') {
                    continue;
                }
                $length = strlen($chunk);
                $totalBytes += $length;
                if ($totalBytes > $this->maxBytes || ($usedBytes + $totalBytes) > $this->quotaBytes) {
                    $failed = self::fail(413, ErrorCodeRegistry::FILE_TOO_LARGE);
                    break;
                }
                if (strlen($headerBytes) < 4) {
                    $headerBytes .= substr($chunk, 0, 4 - strlen($headerBytes));
                    if (strlen($headerBytes) === 4 && $headerBytes !== self::ZIP_MAGIC) {
                        $failed = self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
                        break;
                    }
                }
                hash_update($hasher, $chunk);
                $written = fwrite($dest, $chunk);
                if ($written !== $length) {
                    $failed = self::fail(500, ErrorCodeRegistry::INTERNAL_ERROR);
                    break;
                }
            }
        } finally {
            fclose($dest);
        }

        if ($failed !== null || $totalBytes < 4 || $headerBytes !== self::ZIP_MAGIC) {
            if (is_file($targetPath)) {
                unlink($targetPath);
            }

            return $failed ?? self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        chmod($targetPath, 0600);

        return [
            'ok' => true,
            'path' => $targetPath,
            'sha256' => hash_final($hasher),
            'size_bytes' => $totalBytes,
            'original_name' => mb_substr(basename($fileName), 0, 255),
        ];
    }

    /** @return array{ok: false, status: int, code: string, message: string}|null */
    private static function checkFileName(string $fileName): ?array
    {
        $lower = strtolower(trim($fileName));
        if ($lower === '') {
            return self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }
        if (str_ends_with($lower, '.phar') || str_ends_with($lower, '.so')) {
            return self::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN);
        }
        if (!str_ends_with($lower, '.zip')) {
            return self::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID);
        }

        return null;
    }

    private function ensureDir(): bool
    {
        if (is_dir($this->quarantineDir)) {
            return true;
        }

        return mkdir($this->quarantineDir, 0700, true) || is_dir($this->quarantineDir);
    }

    private function usedQuotaBytes(): int
    {
        if (!is_dir($this->quarantineDir)) {
            return 0;
        }
        $entries = scandir($this->quarantineDir);
        if (!is_array($entries)) {
            return 0;
        }
        $sum = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = rtrim($this->quarantineDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $entry;
            if ($entry === 'quota.lock') {
                continue;
            }
            if (is_file($path)) {
                $size = filesize($path);
                if (is_int($size) && $size > 0) {
                    $sum += $size;
                }
            }
        }

        return $sum;
    }

    /** @return array{ok: false, status: int, code: string, message: string} */
    private static function fail(int $status, string $code): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'code' => $code,
            'message' => ErrorText::forCode($code),
        ];
    }
}
