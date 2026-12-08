<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Domain\File\SecureObjectStorage;

/**
 * 本机安全磁盘适配器：根内限定 + lstat 拒软链 + 原子写 + 显式权限位。
 * 对象键第一段强制是组织号，适配器实例绑定同一组织号；跨组织键直接拒绝。
 * 存储根在 web 根之外，原始文件名只写元数据，不进入对象键。
 */
final class LocalFileStorage implements SecureObjectStorage
{
    private function __construct(
        private readonly SafeFs $safe,
        private readonly int $orgId,
        private readonly ?TemporaryUrlSigner $signer,
        private readonly string $downloadPath,
    ) {
    }

    public static function open(
        string $root,
        int $orgId = 1,
        ?TemporaryUrlSigner $signer = null,
        string $downloadPath = '/api/admin/v1/file-objects/download',
    ): self {
        if ($root === '' || $orgId < 1) {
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

        return new self($safe, $orgId, $signer, $downloadPath);
    }

    /**
     * 兼容既有上传入口：流式写入并返回随机对象键字符串。
     *
     * @param resource $stream
     */
    public function writeStream(mixed $stream): string
    {
        return $this->write($stream);
    }

    /**
     * @param resource $stream
     */
    public function write(mixed $stream, ?int $maxBytes = null): string
    {
        $key = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $candidate = ObjectKey::mint($this->orgId);
            if (!$this->exists($candidate->value)) {
                $key = $candidate;
                break;
            }
        }
        if (!$key instanceof ObjectKey) {
            throw FileException::internal('无法分配文件存储键');
        }
        $this->put($key->value, $stream, $maxBytes);

        return $key->value;
    }

    /**
     * @param resource $stream
     */
    public function put(string $key, mixed $stream, ?int $maxBytes = null): int
    {
        $objectKey = $this->key($key);
        if (!is_resource($stream)) {
            throw FileException::invalid(['file' => ['上传内容不是可读流']]);
        }
        if (!rewind($stream)) {
            throw FileException::internal('无法读取上传内容');
        }
        try {
            return $this->safe->writeStream($objectKey->value, $stream, 0640, $maxBytes);
        } catch (SafeFsException $error) {
            if ($error->reason === SafeFsException::SIZE_EXCEEDED) {
                throw FileException::tooLarge();
            }

            throw FileException::internal('文件写入失败', $error);
        }
    }

    /**
     * @return resource
     */
    public function read(string $key): mixed
    {
        $path = $this->localPath($key);
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw FileException::notFound();
        }

        return $stream;
    }

    public function exists(string $key): bool
    {
        $relative = $this->readableRelative($key);
        try {
            return $this->safe->kind($relative) === 'file';
        } catch (SafeFsException $error) {
            throw FileException::internal('无法读取存储', $error);
        }
    }

    public function delete(string $key): void
    {
        $relative = $this->readableRelative($key);
        try {
            if ($this->safe->kind($relative) === null) {
                return;
            }
            $this->safe->removeFile($relative);
        } catch (SafeFsException $error) {
            throw FileException::internal('文件删除失败', $error);
        }
    }

    public function temporaryUrl(string $key, \DateTimeImmutable $expiresAt): string
    {
        $objectKey = $this->key($key);
        if ($this->signer === null) {
            throw FileException::internal('临时下载签名配置缺失');
        }
        $separator = str_contains($this->downloadPath, '?') ? '&' : '?';

        return $this->downloadPath . $separator . $this->signer->signQuery($objectKey, $expiresAt);
    }

    /** 本机存储下对象键即根目录内相对路径；仅下载响应使用。 */
    public function localPath(string $key): string
    {
        $relative = $this->readableRelative($key);
        try {
            return $this->safe->resolve($relative);
        } catch (SafeFsException $error) {
            throw FileException::internal('文件存储路径不安全', $error);
        }
    }

    /**
     * 只允许升级前已经登记过的扁平随机键继续读/删；新写入与签名下载
     * 仍必须走带组织前缀的严格对象键，兼容口不接受任何路径字符。
     */
    private function readableRelative(string $key): string
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $key) === 1) {
            return $key;
        }

        return $this->key($key)->value;
    }

    private function key(string $key): ObjectKey
    {
        try {
            $objectKey = ObjectKey::parse($key);
        } catch (\InvalidArgumentException $error) {
            throw FileException::internal('存储键无效', $error);
        }
        if (!$objectKey->belongsTo($this->orgId)) {
            throw FileException::denied();
        }

        return $objectKey;
    }
}
