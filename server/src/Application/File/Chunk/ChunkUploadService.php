<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File\Chunk;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\File\BoundedCopier;
use Sandadmin\Application\File\FileSignatureValidator;
use Sandadmin\Application\File\OriginalName;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\File\FileDraft;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileKind;
use Sandadmin\Domain\File\FilePurpose;
use Sandadmin\Domain\File\FileRepository;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Domain\File\SecureObjectStorage;
use Sandadmin\Domain\File\UploadChunk;
use Sandadmin\Domain\File\UploadCompletionListener;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\File\UploadSessionState;
use Sandadmin\Domain\File\UploadSessionStore;
use Sandadmin\Infra\File\FinfoMimeSniffer;

/**
 * 分片上传状态机：初始化 → 乱序/按序写分片 → SHA-256 完整性合并。
 * 会话账本走共享持久化端口，分片与最终对象走统一对象存储端口；
 * 单分片不可变，重复同内容幂等，不同内容拒绝，越界与过期直接拦截。
 */
final class ChunkUploadService
{
    public function __construct(
        private readonly SecureObjectStorage $storage,
        private readonly UploadSessionStore $sessions,
        private readonly FileRepository $files,
        private readonly ChunkUploadPolicy $policy,
        private readonly BoundedCopier $copier,
        private readonly FinfoMimeSniffer $sniffer,
        private readonly FileSignatureValidator $signatures,
        private readonly ?UploadCompletionListener $completionListener = null,
    ) {
    }

    public function begin(
        int $orgId,
        string $originalName,
        int $sizeBytes,
        int $chunkSize,
        string $sha256,
        int $uploaderId,
        FileVisibility $visibility,
        \DateTimeImmutable $now,
    ): UploadSession {
        if ($orgId < 1 || $uploaderId < 1) {
            throw FileException::denied();
        }
        if ($sizeBytes < 1 || $sizeBytes > $this->policy->maxBytes) {
            throw FileException::tooLarge();
        }
        if ($chunkSize < $this->policy->minChunkBytes || $chunkSize > $this->policy->maxChunkBytes) {
            throw FileException::invalid(['chunk_size' => [ErrorText::detail('chunk_size_out_of_range')]]);
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw FileException::invalid(['sha256' => [ErrorText::detail('file_sha256_invalid')]]);
        }
        $chunkCount = intdiv($sizeBytes + $chunkSize - 1, $chunkSize);
        if ($chunkCount > $this->policy->maxChunks) {
            throw FileException::invalid(['chunk_count' => [ErrorText::detail('chunk_count_limit_exceeded')]]);
        }
        $name = OriginalName::sanitize($originalName);
        $extension = OriginalName::extension($name);
        if ($extension === '' || !in_array($extension, $this->policy->allowedExtensions, true)) {
            throw FileException::typeNotAllowed();
        }
        $inflight = $this->sessions->inflightBytes($orgId, $uploaderId, $now);
        if ($inflight['user'] + $sizeBytes > $this->policy->userInflightBytes
            || $inflight['org'] + $sizeBytes > $this->policy->orgInflightBytes
        ) {
            throw FileException::tooLarge();
        }
        $session = new UploadSession(
            id: bin2hex(random_bytes(16)),
            orgId: $orgId,
            originalName: $name,
            extension: $extension,
            sizeBytes: $sizeBytes,
            chunkSize: $chunkSize,
            chunkCount: $chunkCount,
            sha256: $sha256,
            state: UploadSessionState::Open,
            chunks: [],
            createTime: $now,
            expireTime: $now->modify('+' . $this->policy->sessionTtlSeconds . ' seconds'),
            uploaderId: $uploaderId,
            visibility: $visibility,
        );
        $this->sessions->insertWithinQuota(
            $session,
            $this->policy->userInflightBytes,
            $this->policy->orgInflightBytes,
            $now,
        );

        return $session;
    }

    /** @param resource $stream */
    public function writeChunk(
        int $orgId,
        string $sessionId,
        int $uploaderId,
        int $index,
        mixed $stream,
        ?string $sha256,
        \DateTimeImmutable $now,
    ): UploadSession {
        $session = $this->writableSession($orgId, $sessionId, $uploaderId, $now);
        if ($index < 0 || $index >= $session->chunkCount) {
            throw FileException::invalid(['chunk_index' => [ErrorText::detail('chunk_index_out_of_range')]]);
        }
        $expectedBytes = $session->expectedBytesAt($index);
        $pending = $this->copier->copy($stream, $expectedBytes);
        try {
            if ($pending->size !== $expectedBytes) {
                throw FileException::invalid(['chunk' => [ErrorText::detail('chunk_size_mismatch')]]);
            }
            if ($sha256 !== null && !hash_equals(strtolower($sha256), $pending->sha256)) {
                throw FileException::invalid(['sha256' => [ErrorText::detail('chunk_sha256_mismatch')]]);
            }
            $existing = $session->chunks[$index] ?? null;
            if ($existing instanceof UploadChunk) {
                if ($existing->sizeBytes === $pending->size && hash_equals($existing->sha256, $pending->sha256)) {
                    return $session;
                }

                throw FileException::invalid(['chunk' => [ErrorText::detail('same_chunk_content_mismatch')]]);
            }
            $key = $this->chunkKey($session, $index, $pending->sha256);
            $written = $this->storage->put($key, $pending->stream(), $expectedBytes);
            if ($written !== $expectedBytes) {
                try {
                    $this->storage->delete($key);
                } catch (\Throwable) {
                    // 短写对象回收失败时，孤儿分片由清理任务兜底
                }
                throw FileException::internal(ErrorText::detail('chunk_written_length_mismatch'));
            }
            $next = $session->withChunk(new UploadChunk($index, $pending->size, $pending->sha256));
            try {
                $this->sessions->save($next, UploadSessionState::Open);
            } catch (\Throwable $error) {
                try {
                    $this->storage->delete($key);
                } catch (\Throwable) {
                    // 账本拒绝后回收失败时，孤儿分片由清理任务兜底
                }
                throw $error;
            }

            return $next;
        } finally {
            $pending->close();
        }
    }

    public function complete(int $orgId, string $sessionId, int $uploaderId, \DateTimeImmutable $now): UploadSession
    {
        $session = $this->writableSession($orgId, $sessionId, $uploaderId, $now);
        if ($session->missingIndexes() !== []) {
            throw FileException::invalid(['chunks' => [ErrorText::detail('chunks_incomplete')]]);
        }
        $merged = fopen('php://temp/maxmemory:1048576', 'wb+');
        if ($merged === false) {
            throw FileException::internal(ErrorText::detail('merge_temp_file_create_failed'));
        }
        $hash = hash_init('sha256');
        $mergedBytes = 0;
        try {
            for ($index = 0; $index < $session->chunkCount; $index++) {
                $chunk = $session->chunks[$index] ?? null;
                if (!$chunk instanceof UploadChunk) {
                    throw FileException::invalid(['chunks' => [ErrorText::detail('chunks_incomplete')]]);
                }
                $source = $this->storage->read($this->chunkKey($session, $index, $chunk->sha256));
                try {
                    $copied = $this->copyAndHash($source, $merged, $hash);
                } finally {
                    fclose($source);
                }
                if ($copied !== $chunk->sizeBytes || $copied !== $session->expectedBytesAt($index)) {
                    throw FileException::invalid(['chunks' => [ErrorText::detail('chunk_content_corrupted')]]);
                }
                $mergedBytes += $copied;
            }
            if ($mergedBytes !== $session->sizeBytes) {
                throw FileException::invalid(['size_bytes' => [ErrorText::detail('merged_file_size_mismatch')]]);
            }
            if (!rewind($merged)) {
                throw FileException::internal(ErrorText::detail('merged_file_read_failed'));
            }
            $mime = $this->sniffer->sniff($merged);
            $this->signatures->validate(
                $merged,
                $session->extension,
                $mime,
                $this->policy->allowedMimeTypes,
                $this->policy->allowedExtensions,
            );
            $sha256 = hash_final($hash);
            if (!hash_equals($session->sha256, $sha256)) {
                throw FileException::invalid(['sha256' => [ErrorText::detail('merged_file_sha256_mismatch')]]);
            }
            $storageKey = $this->completedObjectKey($session);
            $written = $this->storage->put($storageKey, $merged, $session->sizeBytes);
            if ($written !== $session->sizeBytes) {
                try {
                    $this->storage->delete($storageKey);
                } catch (\Throwable) {
                    // 短写对象回收失败时，孤儿对象由清理任务兜底
                }
                throw FileException::internal(ErrorText::detail('merged_file_written_length_mismatch'));
            }
            $fileId = $this->reusableFileId($session, $mime, $sha256, $storageKey);
            $createdFileId = null;
            if ($fileId === null) {
                try {
                    $fileId = $this->files->insert(new FileDraft(
                        originalName: $session->originalName,
                        kind: FileKind::fromMediaType($mime, $session->extension),
                        mediaType: $mime,
                        extension: $session->extension,
                        sizeBytes: $session->sizeBytes,
                        sha256: $sha256,
                        storageKey: $storageKey,
                        visibility: $session->visibility,
                        purpose: FilePurpose::Attachment,
                        usageTracked: false,
                        uploaderId: $session->uploaderId,
                    ));
                    $createdFileId = $fileId;
                } catch (\Throwable $error) {
                    $fileId = $this->reusableFileId($session, $mime, $sha256, $storageKey);
                    if ($fileId === null) {
                        try {
                            $this->storage->delete($storageKey);
                        } catch (\Throwable) {
                            // 元数据失败后回收对象失败时，对象清理由孤儿清理兜底
                        }
                        throw $error;
                    }
                }
            }
            $completed = $session->withState(UploadSessionState::Completed, $storageKey, $fileId);
            try {
                $this->sessions->save($completed, UploadSessionState::Open);
            } catch (\Throwable $error) {
                $removed = false;
                if ($createdFileId !== null) {
                    try {
                        $removed = $this->files->removeUnreferenced($createdFileId, $storageKey);
                    } catch (\Throwable) {
                        // 元数据回收失败时保留原始账本错误，对象与行由后续清理/重试兜底
                    }
                }
                if ($removed) {
                    try {
                        $this->storage->delete($storageKey);
                    } catch (\Throwable) {
                        // 账本拒绝后对象回收失败时，孤儿对象由清理任务兜底
                    }
                }
                throw $error;
            }
            $this->deleteChunksQuietly($session);
            if ($this->completionListener !== null) {
                try {
                    $this->completionListener->notifyCompleted($completed);
                } catch (\Throwable $error) {
                    error_log('文件上传完成通知失败 ' . $error::class . ': ' . $error->getMessage());
                }
            }

            return $completed;
        } finally {
            fclose($merged);
        }
    }

    public function abort(int $orgId, string $sessionId, int $uploaderId, \DateTimeImmutable $now): UploadSession
    {
        $session = $this->ownedSession($orgId, $sessionId, $uploaderId);
        if ($session->state !== UploadSessionState::Open) {
            return $session;
        }
        if ($session->isExpired($now)) {
            return $this->expire($session);
        }
        $aborted = $session->withState(UploadSessionState::Aborted);
        $this->sessions->save($aborted, UploadSessionState::Open);
        $this->deleteChunksQuietly($session);

        return $aborted;
    }

    /**
     * 清理过期会话，并回收所有终态会话仍挂账的分片对象。
     * 分片到账行就是回收清单：对象删除失败时行保留，下一轮调度按同一行重试。
     */
    public function sweepExpired(int $orgId, \DateTimeImmutable $now, int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        $reclaimed = [];
        $scanned = 0;
        foreach ($this->sessions->expiredOpen($orgId, $now, $limit) as $session) {
            $scanned++;
            try {
                $this->expire($session);
                $reclaimed[$session->id] = true;
            } catch (FileException $error) {
                // 另一个清理/写入执行体已抢先改态时跳过本轮；数据库或存储错误继续抛出，
                // 由调度器原样留到下一轮，不用单个会话卡死整批。
                if ($error->errorCode !== ErrorCodeRegistry::VALIDATION_FAILED) {
                    throw $error;
                }
            }
        }
        $remaining = $limit - $scanned;
        if ($remaining > 0) {
            foreach ($this->sessions->terminalWithChunks($orgId, $remaining) as $session) {
                if ($this->collectChunks($session)) {
                    $reclaimed[$session->id] = true;
                }
            }
        }

        return count($reclaimed);
    }

    public function session(int $orgId, string $sessionId, int $uploaderId): UploadSession
    {
        return $this->ownedSession($orgId, $sessionId, $uploaderId);
    }

    private function writableSession(int $orgId, string $sessionId, int $uploaderId, \DateTimeImmutable $now): UploadSession
    {
        $session = $this->ownedSession($orgId, $sessionId, $uploaderId);
        if ($session->isExpired($now)) {
            $this->expire($session);
            throw FileException::invalid(['upload_session' => [ErrorText::detail('upload_session_expired')]]);
        }
        if (!$session->state->acceptsChunks()) {
            throw FileException::invalid(['upload_session' => [ErrorText::detail('upload_session_state_not_writable')]]);
        }

        return $session;
    }

    private function ownedSession(int $orgId, string $sessionId, int $uploaderId): UploadSession
    {
        $session = $this->sessions->find($orgId, $sessionId);
        if (!$session instanceof UploadSession || $session->orgId !== $orgId || $session->uploaderId !== $uploaderId) {
            throw FileException::notFound();
        }

        return $session;
    }

    private function expire(UploadSession $session): UploadSession
    {
        if ($session->state !== UploadSessionState::Open) {
            return $session;
        }
        $expired = $session->withState(UploadSessionState::Expired);
        $this->sessions->save($expired, UploadSessionState::Open);
        $this->deleteChunksQuietly($session);

        return $expired;
    }

    /**
     * @param resource $source
     * @param resource $target
     * @param \HashContext $hash
     */
    private function copyAndHash(mixed $source, mixed $target, mixed $hash): int
    {
        $bytes = 0;
        while (!feof($source)) {
            $part = fread($source, BoundedCopier::CHUNK_BYTES);
            if ($part === false) {
                throw FileException::internal(ErrorText::detail('chunk_read_failed'));
            }
            if ($part === '') {
                break;
            }
            hash_update($hash, $part);
            $offset = 0;
            $length = strlen($part);
            while ($offset < $length) {
                $written = fwrite($target, substr($part, $offset));
                if ($written === false || $written === 0) {
                    throw FileException::internal(ErrorText::detail('merged_file_write_failed'));
                }
                $offset += $written;
                $bytes += $written;
            }
        }

        return $bytes;
    }

    /** 完成结果键由会话号与内容摘要确定；中断重试写同一键，不产生重复对象。 */
    private function completedObjectKey(UploadSession $session): string
    {
        $objectName = substr(hash('sha256', 'sand-file-object/' . $session->id . '/' . $session->sha256), 0, 32);

        return ObjectKey::forPath($session->orgId, [$objectName])->value;
    }

    /** 元数据已存在时必须与本次合并结果完全一致，才允许作为幂等重试复用。 */
    private function reusableFileId(UploadSession $session, string $mime, string $sha256, string $storageKey): ?int
    {
        $record = $this->files->findByStorageKey($storageKey);
        if ($record === null) {
            return null;
        }
        if ($record->originalName !== $session->originalName
            || $record->mediaType !== $mime
            || $record->extension !== $session->extension
            || $record->sizeBytes !== $session->sizeBytes
            || $record->sha256 !== $sha256
            || $record->visibility !== $session->visibility
            || $record->purpose !== FilePurpose::Attachment
            || $record->uploaderId !== $session->uploaderId
        ) {
            throw FileException::internal(ErrorText::detail('file_metadata_conflicts_merged_chunks'));
        }

        return $record->id;
    }

    private function chunkKey(UploadSession $session, int $index, string $sha256): string
    {
        $name = str_pad((string) $index, 6, '0', STR_PAD_LEFT) . '-' . substr($sha256, 0, 16);

        return ObjectKey::forPath(
            $session->orgId,
            ['uploads', $session->id, 'chunks', $name],
        )->value;
    }

    private function deleteChunksQuietly(UploadSession $session): void
    {
        $this->collectChunks($session);
    }

    /** 删除对象成功才删除到账行；任一片失败就返回 false，让调度按剩余行重试。 */
    private function collectChunks(UploadSession $session): bool
    {
        $complete = true;
        foreach ($session->chunks as $index => $chunk) {
            try {
                $this->storage->delete($this->chunkKey($session, $index, $chunk->sha256));
                $this->sessions->removeChunk($session->orgId, $session->id, $index);
            } catch (\Throwable) {
                $complete = false;
            }
        }

        return $complete;
    }
}
