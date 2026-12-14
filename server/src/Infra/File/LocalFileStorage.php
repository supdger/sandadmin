<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Domain\File\SecureObjectStorage;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Tenancy\OrgScopeGuard;

/**
 * 本机安全磁盘适配器：根内限定 + lstat 拒软链 + 原子写 + 显式权限位。
 * 对象键使用 org/<组织号>/ 前缀；绑定组织的适配器拒绝跨组织键。
 * 组织作用域实例只许随请求/任务短期持有，每次取用都复核活动上下文。
 */
final class LocalFileStorage implements SecureObjectStorage
{
    private function __construct(
        private readonly SafeFs $safe,
        private readonly ?int $orgId,
        private readonly ?TemporaryUrlSigner $signer,
        private readonly string $downloadPath,
        private readonly ?OrgContextInterface $org,
        private readonly ?OrgContextStore $orgContexts,
    ) {
    }

    /**
     * orgId 为空表示多组织适配器：每次写入由调用方显式给组织，
     * 读取仍按对象键自带组织前缀解析；非空调用方只能碰绑定组织。
     */
    public static function open(
        string $root,
        ?int $orgId = 1,
        ?TemporaryUrlSigner $signer = null,
        string $downloadPath = '/api/admin/v1/file-objects/download',
    ): self {
        return self::openBase($root, $orgId, $signer, $downloadPath, null, null);
    }

    /** 按当前组织打开租户文件存储；实例不得放进进程级单例。 */
    public static function openScoped(
        string $root,
        OrgContextInterface $org,
        ?OrgContextStore $orgContexts = null,
        ?TemporaryUrlSigner $signer = null,
        string $downloadPath = '/api/admin/v1/file-objects/download',
    ): self {
        $orgId = $org->orgId();
        if ($orgId === null) {
            throw FileException::internal(\Sandadmin\Application\Error\ErrorText::detail('org_context_missing_id'));
        }

        return self::openBase($root, $orgId, $signer, $downloadPath, $org, $orgContexts);
    }

    private static function openBase(
        string $root,
        ?int $orgId,
        ?TemporaryUrlSigner $signer,
        string $downloadPath,
        ?OrgContextInterface $org,
        ?OrgContextStore $orgContexts,
    ): self {
        if ($root === '' || ($orgId !== null && $orgId < 1)) {
            throw FileException::internal('存储配置无效');
        }
        try {
            $safe = SafeFs::open($root);
        } catch (SafeFsException $error) {
            throw FileException::internal('存储目录不可用', $error);
        }
        if (!is_writable($safe->root())) {
            throw FileException::internal('存储目录不可用');
        }

        return new self($safe, $orgId, $signer, $downloadPath, $org, $orgContexts);
    }

    /**
     * 兼容既有上传入口：流式写入并返回随机对象键字符串。
     *
     * @param resource $stream
     */
    public function writeStream(mixed $stream, ?int $orgId = null): string
    {
        return $this->write($stream, null, $orgId);
    }

    /**
     * @param resource $stream
     */
    public function write(mixed $stream, ?int $maxBytes = null, ?int $orgId = null): string
    {
        $this->assertActiveScope();
        $writeOrgId = $orgId ?? $this->orgId;
        if ($writeOrgId === null) {
            throw FileException::internal(ErrorText::detail('multi_org_storage_org_id_missing'));
        }
        $key = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $candidate = ObjectKey::mint($writeOrgId);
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
        $this->assertActiveScope();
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
        $this->assertActiveScope();
        $relative = $this->readableRelative($key);
        try {
            return $this->safe->openRead($relative);
        } catch (SafeFsException $error) {
            if ($error->reason === SafeFsException::READ_FAILED) {
                throw FileException::notFound();
            }

            throw FileException::internal(ErrorText::detail('file_read_failed'), $error);
        }
    }

    /** 本地驱动测试与运维诊断用绝对路径；键仍先过当前组织 readableRelative 校验。 */
    public function localPath(string $key): string
    {
        $this->assertActiveScope();

        return $this->safe->resolve($this->readableRelative($key));
    }

    public function exists(string $key): bool
    {
        $this->assertActiveScope();
        $relative = $this->readableRelative($key);
        try {
            return $this->safe->kind($relative) === 'file';
        } catch (SafeFsException $error) {
            throw FileException::internal('无法读取存储', $error);
        }
    }

    public function delete(string $key): void
    {
        $this->assertActiveScope();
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

    /**
     * 把已授权访问确认过的旧扁平键迁入组织前缀。目标键由旧随机名确定推出；
     * 并发或上次中断已搬走时返回同一目标键，调用方再条件修正元数据。
     */
    public function migrateLegacyKey(string $key, int $orgId): string
    {
        $this->assertActiveScope();
        if ($this->orgId !== null && $this->orgId !== $orgId) {
            throw FileException::denied();
        }
        if (preg_match('/\A[a-f0-9]{32}\z/', $key) !== 1) {
            throw FileException::internal(ErrorText::detail('legacy_flat_storage_key_invalid'));
        }
        try {
            $target = ObjectKey::forPath($orgId, [$key])->value;
            $targetKind = $this->safe->kind($target);
            $sourceKind = $this->safe->kind($key);
            if ($targetKind === 'file' && $sourceKind === null) {
                return $target;
            }
            if ($targetKind !== null) {
                throw FileException::internal(ErrorText::detail('legacy_file_key_migration_target_conflict'));
            }
            if ($sourceKind !== 'file') {
                throw FileException::notFound();
            }
            $this->safe->makeDir('org/' . $orgId);
            try {
                $this->safe->moveWithin($key, $target);
            } catch (SafeFsException $error) {
                clearstatcache(true);
                if ($error->reason === SafeFsException::MOVE_FAILED
                    && $this->safe->kind($target) === 'file'
                    && $this->safe->kind($key) === null
                ) {
                    return $target;
                }
                throw $error;
            }

            return $target;
        } catch (FileException $error) {
            throw $error;
        } catch (\InvalidArgumentException|SafeFsException $error) {
            throw FileException::internal(ErrorText::detail('legacy_file_key_migration_failed'), $error);
        }
    }

    public function temporaryUrl(string $key, \DateTimeImmutable $expiresAt): string
    {
        $this->assertActiveScope();
        $objectKey = $this->key($key);
        if ($this->signer === null) {
            throw FileException::internal(ErrorText::detail('temporary_download_signature_config_missing'));
        }
        $separator = str_contains($this->downloadPath, '?') ? '&' : '?';

        return $this->downloadPath . $separator . $this->signer->signQuery($objectKey, $expiresAt);
    }

    /**
     * 只允许升级前已经登记过的扁平随机键继续读/删；新写入与签名下载
     * 仍必须走带组织前缀的严格对象键，兼容口不接受任何路径字符。
     */
    private function readableRelative(string $key): string
    {
        if ($this->org === null && preg_match('/\A[a-f0-9]{32}\z/', $key) === 1) {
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
        if ($this->orgId !== null && !$objectKey->belongsTo($this->orgId)) {
            throw FileException::denied();
        }

        return $objectKey;
    }

    private function assertActiveScope(): void
    {
        if ($this->org instanceof OrgContextInterface) {
            OrgScopeGuard::requireActive($this->org, $this->orgContexts);
        }
    }
}
