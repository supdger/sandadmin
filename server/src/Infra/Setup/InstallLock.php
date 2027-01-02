<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

/**
 * 安装锁：文件在就说明已经安装或曾有安装进行到一半；安装完成前
 * 任何重复执行都拒绝覆盖。锁内不记录口令、密钥或数据库密码。
 */
final class InstallLock
{
    public function __construct(private readonly string $path)
    {
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }

    public function acquire(string $version): void
    {
        $parent = dirname($this->path);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new SetupException('无法创建安装锁目录：' . $parent);
        }
        $payload = [
            'state' => 'running',
            'host_version' => $version,
            'started_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new SetupException('安装锁序列化失败');
        }
        if (file_exists($this->path)) {
            throw new SetupException('检测到安装锁，拒绝重复安装：' . $this->path);
        }
        $handle = fopen($this->path, 'x');
        if ($handle === false) {
            throw new SetupException('安装锁创建失败，可能已有并发安装：' . $this->path);
        }
        fwrite($handle, $json . "\n");
        fclose($handle);
        chmod($this->path, 0600);
    }

    /** @param array<string, string> $extra */
    public function complete(string $version, array $extra): void
    {
        $payload = array_merge([
            'state' => 'installed',
            'host_version' => $version,
            'installed_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $extra);
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || file_put_contents($this->path, $json . "\n", LOCK_EX) === false) {
            throw new SetupException('安装锁写入失败：' . $this->path);
        }
        chmod($this->path, 0600);
    }

    public function release(): void
    {
        if (is_file($this->path) && !unlink($this->path)) {
            throw new SetupException('安装失败后无法清理安装锁：' . $this->path);
        }
    }
}
