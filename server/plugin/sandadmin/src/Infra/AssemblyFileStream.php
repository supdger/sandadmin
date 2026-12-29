<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 从已验证装配快照的内存字节装载 PHP 文件。
 *
 * PHP 的 require 只能读流或路径；该适配器把快照字节暴露成只读流，
 * 避免验证后又从磁盘二次读取同一份配置或路由。
 */
final class AssemblyFileStream
{
    public const SCHEME = 'sandasm';

    /** @var mixed 由 PHP 流层注入的上下文资源。 */
    public mixed $context;

    private string $content = '';

    private int $position = 0;

    public static function register(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            return;
        }
        if (!stream_wrapper_register(self::SCHEME, self::class)) {
            throw KernelLocationException::invalidAssembly(self::SCHEME, '装配内存流注册失败');
        }
    }

    public static function uriFor(string $file): string
    {
        $normalized = str_replace('\\', '/', $file);
        if (preg_match('/^[A-Za-z]:\//', $normalized) === 1) {
            $normalized = '/' . $normalized;
        }

        return self::SCHEME . '://' . $normalized;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (!in_array($mode, ['r', 'rb'], true)) {
            return false;
        }
        $file = self::pathFromUri($path);
        $snapshot = AssemblyConfig::snapshot();
        $content = $file === null || $snapshot === null ? null : $snapshot->content($file);
        if (!is_string($content)) {
            return false;
        }
        if (($options & STREAM_USE_PATH) === STREAM_USE_PATH) {
            $openedPath = $file;
        }
        $this->content = $content;
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $result = substr($this->content, $this->position, $count);
        $this->position += strlen($result);

        return $result;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->content) + $offset,
            default => -1,
        };
        if ($target < 0 || $target > strlen($this->content)) {
            return false;
        }
        $this->position = $target;

        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return $this->stat();
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $file = self::pathFromUri($path);
        $snapshot = AssemblyConfig::snapshot();
        if ($file === null || $snapshot === null || $snapshot->content($file) === null) {
            return false;
        }

        return $this->stat(strlen((string) $snapshot->content($file)));
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        $this->content = '';
        $this->position = 0;
    }

    /** @return array<string, int> */
    private function stat(?int $size = null): array
    {
        return [
            'dev' => 0,
            'ino' => 0,
            'mode' => 0100444,
            'nlink' => 1,
            'uid' => 0,
            'gid' => 0,
            'rdev' => 0,
            'size' => $size ?? strlen($this->content),
            'atime' => 0,
            'mtime' => 0,
            'ctime' => 0,
            'blksize' => -1,
            'blocks' => -1,
        ];
    }

    private static function pathFromUri(string $uri): ?string
    {
        $prefix = self::SCHEME . '://';
        if (!str_starts_with($uri, $prefix)) {
            return null;
        }
        $path = substr($uri, strlen($prefix));
        if (preg_match('/^\/[A-Za-z]:\//', $path) === 1) {
            $path = substr($path, 1);
        }

        return $path === '' ? null : $path;
    }
}
