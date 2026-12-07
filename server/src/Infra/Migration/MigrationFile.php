<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 一份迁移文件的元数据与不可变字节：目录加载时一次性读入，
 * 执行期只允许使用这份内存字节，避免计划校验后文件被替换。
 */
final class MigrationFile
{
    private function __construct(
        public readonly string $namespace,
        public readonly string $version,
        public readonly string $name,
        public readonly string $path,
        public readonly string $checksum,
        public readonly ?string $releaseVersion,
        public readonly ?string $downPath,
        public readonly ?string $downName,
        private readonly string $sqlBytes,
        private readonly ?string $downSqlBytes,
        private readonly ?string $downChecksumValue,
    ) {
    }

    /**
     * @param string $name 文件名，须为 <4位序号>_<动词>_<对象>.sql（不含 .down.sql）
     */
    public static function fromPath(string $namespace, string $dir, string $name): self
    {
        if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $name, $match) !== 1
            || str_ends_with($name, '.down.sql')) {
            throw new \InvalidArgumentException("迁移文件名不合规范：{$name}");
        }
        if ($match[1] === '0000') {
            throw new \InvalidArgumentException('迁移版本 0000 保留为空结构边界，不允许作为文件版本');
        }
        $path = $dir . '/' . $name;
        $content = file_get_contents($path);
        if ($content === false) {
            throw new \InvalidArgumentException("迁移文件不可读：{$path}");
        }
        $releaseVersion = null;
        if (preg_match('/迁移版本（release_version）：\s*([0-9][0-9A-Za-z.\-]*)/', $content, $ver) === 1) {
            $releaseVersion = $ver[1];
        }
        $downName = substr($name, 0, -4) . '.down.sql';
        $downPath = $dir . '/' . $downName;
        $downBytes = null;
        $downChecksum = null;
        if (!is_file($downPath)) {
            $downName = null;
            $downPath = null;
        } else {
            $downBytes = file_get_contents($downPath);
            if ($downBytes === false) {
                throw new \InvalidArgumentException("回退文件不可读：{$downPath}");
            }
            $downChecksum = hash('sha256', $downBytes);
        }

        return new self(
            $namespace,
            $match[1],
            $name,
            $path,
            hash('sha256', $content),
            $releaseVersion,
            $downPath,
            $downName,
            $content,
            $downBytes,
            $downChecksum,
        );
    }

    public function hasDown(): bool
    {
        return $this->downSqlBytes !== null;
    }

    public function sql(): string
    {
        return $this->sqlBytes;
    }

    public function downSql(): string
    {
        if ($this->downSqlBytes === null) {
            throw new \LogicException("迁移 {$this->name} 没有回退文件");
        }

        return $this->downSqlBytes;
    }

    /**
     * 回退文件的 sha256；没有回退文件时不许调用（先查 hasDown）。
     */
    public function downChecksum(): string
    {
        if ($this->downChecksumValue === null) {
            throw new \LogicException("迁移 {$this->name} 没有回退文件");
        }

        return $this->downChecksumValue;
    }
}
