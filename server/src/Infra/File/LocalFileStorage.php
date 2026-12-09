<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\OrgKeyGuard;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Tenancy\OrgScopeGuard;

/**
 * 1.0 只接本机磁盘，一切写/删/判存都经 SafeFs 收口（M-03）：
 * 根内限定 + lstat 拒软链 + 原子写 + 显式权限位。
 * 对象键是随机生成的 storage_key，原始文件名只写 sand_system_file 元数据；
 * 存储根在 web 根之外（config/file.php 默认 runtime/files）。
 */
final class LocalFileStorage
{
    public const KEY_PATTERN = '/\A[a-f0-9]{32}\z/';

    private function __construct(
        private readonly SafeFs $safe,
        private readonly string $root,
        private readonly ?OrgContextInterface $org,
        private readonly ?OrgContextStore $orgContexts,
    ) {
    }

    public static function open(string $root): self
    {
        return self::openWithOrg($root, null);
    }

    /**
     * 按当前组织打开租户文件存储。实例只许随请求/任务短期持有，
     * 不得放进进程级单例，否则组织上下文会跨请求串号。
     */
    public static function openScoped(string $root, OrgContextInterface $org, ?OrgContextStore $orgContexts = null): self
    {
        return self::openWithOrg($root, $org, $orgContexts);
    }

    private static function openWithOrg(string $root, ?OrgContextInterface $org, ?OrgContextStore $orgContexts = null): self
    {
        if ($root === '') {
            throw FileException::internal('存储配置无效');
        }
        try {
            $safe = SafeFs::open($root);
        } catch (SafeFsException $error) {
            throw FileException::internal('存储目录不可用', $error);
        }
        $resolved = $safe->root();
        if (!is_writable($resolved)) {
            throw FileException::internal('存储目录不可用');
        }

        return new self($safe, $resolved, $org, $orgContexts);
    }

    /**
     * 流式写入并返回随机对象键；键冲突时重试。
     * 写盘经 SafeFs 原子写：同目录临时文件 + rename 落位，权限位显式 0640。
     *
     * @param resource $stream
     */
    public function writeStream(mixed $stream): string
    {
        $this->assertActiveScope();
        if (!is_resource($stream)) {
            throw FileException::invalid(['file' => ['上传内容不是可读流']]);
        }
        if (!rewind($stream)) {
            throw FileException::internal('无法读取上传内容');
        }
        try {
            $key = $this->allocateKey();
            $this->safe->writeStream($key, $stream, 0640);
        } catch (SafeFsException $error) {
            throw FileException::internal('文件写入失败', $error);
        }

        return $key;
    }

    public function exists(string $key): bool
    {
        $this->assertActiveScope();
        $this->assertKey($key);
        try {
            return $this->safe->kind($key) === 'file';
        } catch (SafeFsException $error) {
            throw FileException::internal('无法读取存储', $error);
        }
    }

    public function delete(string $key): void
    {
        $this->assertActiveScope();
        $this->assertKey($key);
        try {
            if ($this->safe->kind($key) === null) {
                return;
            }
            $this->safe->removeFile($key);
        } catch (SafeFsException $error) {
            throw FileException::internal('文件删除失败', $error);
        }
    }

    /** 本机存储下对象键即根目录内相对路径；仅下载响应使用。 */
    public function localPath(string $key): string
    {
        $this->assertActiveScope();
        $this->assertKey($key);

        return $this->root . DIRECTORY_SEPARATOR . $key;
    }

    private function assertActiveScope(): void
    {
        if ($this->org instanceof OrgContextInterface) {
            OrgScopeGuard::requireActive($this->org, $this->orgContexts);
        }
    }

    private function assertKey(string $key): void
    {
        $objectName = $key;
        if ($this->org !== null) {
            try {
                OrgKeyGuard::requireStorageKey($this->org, $key);
            } catch (OrgKeyException $error) {
                throw FileException::internal('storage key organization prefix is invalid', $error);
            }
            $objectName = substr($key, strlen($this->org->storagePrefix()));
        }
        if (preg_match(self::KEY_PATTERN, $objectName) !== 1) {
            throw FileException::internal('存储键无效');
        }
    }

    private function allocateKey(): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $objectName = bin2hex(random_bytes(16));
            $key = $this->org === null ? $objectName : OrgKeyGuard::prepareStorageKey($this->org, $objectName);
            if ($this->safe->kind($key) === null) {
                return $key;
            }
        }

        throw FileException::internal('无法分配文件存储键');
    }
}
