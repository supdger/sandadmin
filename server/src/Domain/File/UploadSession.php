<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

use Sandadmin\Application\Error\ErrorText;

/** 分片上传会话的不可变状态快照；每次状态迁移生成新快照再落账。 */
final readonly class UploadSession
{
    /**
     * @param array<int, UploadChunk> $chunks 键为分片序号
     */
    public function __construct(
        public string $id,
        public int $orgId,
        public string $originalName,
        public string $extension,
        public int $sizeBytes,
        public int $chunkSize,
        public int $chunkCount,
        public string $sha256,
        public UploadSessionState $state,
        public array $chunks,
        public \DateTimeImmutable $createTime,
        public \DateTimeImmutable $expireTime,
        public int $uploaderId,
        public FileVisibility $visibility,
        public ?string $storageKey = null,
        public ?int $fileId = null,
    ) {
        if (preg_match('/\A[a-f0-9]{32}\z/', $this->id) !== 1
            || $this->orgId < 1
            || $this->sizeBytes < 1
            || $this->chunkSize < 1
            || $this->chunkCount < 1
            || $this->uploaderId < 1
            || ($this->fileId !== null && $this->fileId < 1)
            || preg_match('/\A[0-9a-f]{64}\z/', $this->sha256) !== 1
        ) {
            throw new \InvalidArgumentException(ErrorText::detail('upload_session_format_invalid'));
        }
        if (intdiv($this->sizeBytes + $this->chunkSize - 1, $this->chunkSize) !== $this->chunkCount) {
            throw new \InvalidArgumentException(ErrorText::detail('upload_session_chunk_count_mismatch'));
        }
        foreach ($this->chunks as $index => $chunk) {
            if ($chunk->index !== $index) {
                throw new \InvalidArgumentException(ErrorText::detail('upload_session_chunk_ledger_mismatch'));
            }
            if ($index >= $this->chunkCount) {
                throw new \InvalidArgumentException(ErrorText::detail('upload_session_has_out_of_range_chunk'));
            }
        }
        if ($this->state !== UploadSessionState::Completed && ($this->storageKey !== null || $this->fileId !== null)) {
            throw new \InvalidArgumentException(ErrorText::detail('unfinished_session_final_object_forbidden'));
        }
        if ($this->state === UploadSessionState::Completed && ($this->storageKey === null || $this->fileId === null)) {
            throw new \InvalidArgumentException(ErrorText::detail('completed_session_final_object_file_id_required'));
        }
    }

    public function expectedBytesAt(int $index): int
    {
        if ($index < 0 || $index >= $this->chunkCount) {
            throw new \InvalidArgumentException(ErrorText::detail('chunk_index_out_of_range'));
        }
        if ($index < $this->chunkCount - 1) {
            return $this->chunkSize;
        }
        $remainder = $this->sizeBytes % $this->chunkSize;

        return $remainder === 0 ? $this->chunkSize : $remainder;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expireTime->getTimestamp() <= $now->getTimestamp();
    }

    /** @return list<int> */
    public function missingIndexes(): array
    {
        $missing = [];
        for ($index = 0; $index < $this->chunkCount; $index++) {
            if (!isset($this->chunks[$index])) {
                $missing[] = $index;
            }
        }

        return $missing;
    }

    public function withChunk(UploadChunk $chunk): self
    {
        $chunks = $this->chunks;
        $chunks[$chunk->index] = $chunk;
        ksort($chunks);

        return new self(
            id: $this->id,
            orgId: $this->orgId,
            originalName: $this->originalName,
            extension: $this->extension,
            sizeBytes: $this->sizeBytes,
            chunkSize: $this->chunkSize,
            chunkCount: $this->chunkCount,
            sha256: $this->sha256,
            state: $this->state,
            chunks: $chunks,
            createTime: $this->createTime,
            expireTime: $this->expireTime,
            uploaderId: $this->uploaderId,
            visibility: $this->visibility,
            storageKey: $this->storageKey,
            fileId: $this->fileId,
        );
    }

    public function withState(UploadSessionState $state, ?string $storageKey = null, ?int $fileId = null): self
    {
        return new self(
            id: $this->id,
            orgId: $this->orgId,
            originalName: $this->originalName,
            extension: $this->extension,
            sizeBytes: $this->sizeBytes,
            chunkSize: $this->chunkSize,
            chunkCount: $this->chunkCount,
            sha256: $this->sha256,
            state: $state,
            chunks: $this->chunks,
            createTime: $this->createTime,
            expireTime: $this->expireTime,
            uploaderId: $this->uploaderId,
            visibility: $this->visibility,
            storageKey: $storageKey,
            fileId: $fileId,
        );
    }
}
