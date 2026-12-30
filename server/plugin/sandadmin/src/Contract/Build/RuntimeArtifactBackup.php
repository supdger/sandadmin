<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/** 宿主运行期契约产物快照；用于激活失败恢复，也可签名封入本代次供回退恢复。 */
final class RuntimeArtifactBackup
{
    /** @param array<string, string|null> $files 仓内相对路径 => 原字节（null 表示原文件不存在） */
    private function __construct(
        private readonly string $repoRoot,
        private readonly array $files,
    ) {
    }

    /**
     * 从内存渲染结果直接构造完整快照，避免候选构建阶段先改写现役磁盘文件。
     * @param array<string, string> $files 仓内相对路径 => 完整字节
     */
    public static function fromFiles(string $repoRoot, array $files): self
    {
        $normalized = [];
        foreach ($files as $relative => $bytes) {
            self::assertRelative($relative);
            $normalized[$relative] = $bytes;
        }
        ksort($normalized, SORT_STRING);

        return new self(rtrim($repoRoot, '/'), $normalized);
    }

    /**
     * @param list<string> $paths 仓内相对路径
     */
    public static function capture(string $repoRoot, array $paths): self
    {
        $files = [];
        foreach ($paths as $relative) {
            self::assertRelative($relative);
            $absolute = rtrim($repoRoot, '/') . '/' . $relative;
            if (is_link($absolute)) {
                throw new \RuntimeException('运行期契约产物禁止符号链接：' . $relative);
            }
            if (is_file($absolute)) {
                $bytes = file_get_contents($absolute);
                if (!is_string($bytes)) {
                    throw new \RuntimeException('运行期契约产物不可读：' . $relative);
                }
                $files[$relative] = $bytes;
                continue;
            }
            if (file_exists($absolute)) {
                throw new \RuntimeException('运行期契约产物路径类型非法：' . $relative);
            }
            $files[$relative] = null;
        }

        return new self(rtrim($repoRoot, '/'), $files);
    }

    /**
     * 序列化为可随装配清单签名保护的不可变快照。
     * @return array{format_version: int, files: array<string, array<string, mixed>>}
     */
    public function toDocument(): array
    {
        $snapshot = $this->files;
        ksort($snapshot, SORT_STRING);
        $files = [];
        foreach ($snapshot as $relative => $bytes) {
            if ($bytes === null) {
                $files[$relative] = ['missing' => true];
                continue;
            }
            $files[$relative] = [
                'content_base64' => base64_encode($bytes),
                'sha256' => hash('sha256', $bytes),
            ];
        }

        return ['format_version' => 1, 'files' => $files];
    }

    /**
     * 从已验签装配成员还原快照对象；成员摘要已由装配门禁逐字节核对。
     * @param array<string, mixed> $document
     */
    public static function fromDocument(string $repoRoot, array $document): self
    {
        if (($document['format_version'] ?? null) !== 1 || !is_array($document['files'] ?? null)) {
            throw new \RuntimeException('运行期契约产物快照格式非法');
        }
        $files = [];
        foreach ($document['files'] as $relative => $entry) {
            if (!is_string($relative)) {
                throw new \RuntimeException('运行期契约产物快照路径非法');
            }
            self::assertRelative($relative);
            if (!is_array($entry)) {
                throw new \RuntimeException('运行期契约产物快照条目非法：' . $relative);
            }
            $keys = array_keys($entry);
            sort($keys);
            if ($keys === ['missing']) {
                if ($entry['missing'] !== true) {
                    throw new \RuntimeException('运行期契约产物快照缺失标记非法：' . $relative);
                }
                $files[$relative] = null;
                continue;
            }
            if ($keys !== ['content_base64', 'sha256']) {
                throw new \RuntimeException('运行期契约产物快照字段非法：' . $relative);
            }
            $encoded = $entry['content_base64'];
            $digest = $entry['sha256'];
            if (!is_string($encoded) || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw new \RuntimeException('运行期契约产物快照编码非法：' . $relative);
            }
            $bytes = base64_decode($encoded, true);
            if (!is_string($bytes) || !hash_equals($digest, hash('sha256', $bytes))) {
                throw new \RuntimeException('运行期契约产物快照摘要非法：' . $relative);
            }
            $files[$relative] = $bytes;
        }

        return new self(rtrim($repoRoot, '/'), $files);
    }

    /** 签名封入某一代次的快照必须描述该代次的完整文件内容，不允许用“缺失”充当目标状态。 */
    public function assertComplete(): void
    {
        foreach ($this->files as $relative => $bytes) {
            if ($bytes === null) {
                throw new \RuntimeException('运行期契约产物快照缺少目标文件内容：' . $relative);
            }
        }
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_keys($this->files);
    }

    /** @return array<string, string|null> 仓内相对路径 => 字节 */
    public function files(): array
    {
        return $this->files;
    }

    /** 恢复全部快照；使用同目录临时文件 + rename 原子替换，绝不留半写文件。 */
    public function restore(): void
    {
        foreach ($this->files as $relative => $bytes) {
            $absolute = $this->repoRoot . '/' . $relative;
            if ($bytes === null) {
                if ((is_file($absolute) || is_link($absolute)) && !unlink($absolute)) {
                    throw new \RuntimeException('运行期契约产物回滚删除失败：' . $relative);
                }
                continue;
            }
            if (is_link($absolute)) {
                throw new \RuntimeException('运行期契约产物禁止符号链接：' . $relative);
            }
            $parent = dirname($absolute);
            if (!is_dir($parent) && !mkdir($parent, 0o755, true) && !is_dir($parent)) {
                throw new \RuntimeException('运行期契约产物回滚目录创建失败：' . $relative);
            }
            $stage = $parent . '/.' . basename($absolute) . '.stage-' . getmypid() . '-' . bin2hex(random_bytes(4));
            if (file_put_contents($stage, $bytes, LOCK_EX) === false) {
                @unlink($stage);
                throw new \RuntimeException('运行期契约产物回滚写入失败：' . $relative);
            }
            if (!rename($stage, $absolute)) {
                @unlink($stage);
                throw new \RuntimeException('运行期契约产物原子替换失败：' . $relative);
            }
        }
    }

    private static function assertRelative(string $relative): void
    {
        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '..') || str_contains($relative, "\0")) {
            throw new \RuntimeException('运行期契约产物路径非法');
        }
    }
}
