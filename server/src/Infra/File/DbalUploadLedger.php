<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Domain\File\UploadChunk;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\File\UploadSessionState;
use Sandadmin\Domain\File\UploadSessionStore;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * sand_system_upload_task / sand_system_upload_chunk 的共享持久化实现。
 * 表结构属于独立候选迁移草案；未应用草案前本适配器不装配。
 */
final readonly class DbalUploadLedger implements UploadSessionStore
{
    private const TASK_COLUMNS = 'session_key, org_id, original_name, extension, size_bytes,'
        . ' chunk_size, chunk_count, sha256, state, uploader_id, visibility, storage_key, file_id, create_time, expire_time';

    private SqlDialect $dialect;

    public function __construct(private Connection $connection)
    {
        $this->dialect = SqlDialect::fromConnection($connection);
    }

    public function insert(UploadSession $session): void
    {
        try {
            $this->connection->insert('sand_system_upload_task', [
                'id' => SnowflakeRuntime::next(),
                'session_key' => $session->id,
                'org_id' => $session->orgId,
                'original_name' => $session->originalName,
                'extension' => $session->extension,
                'size_bytes' => $session->sizeBytes,
                'chunk_size' => $session->chunkSize,
                'chunk_count' => $session->chunkCount,
                'sha256' => $session->sha256,
                'state' => $session->state->value,
                'uploader_id' => $session->uploaderId,
                'visibility' => $session->visibility->value,
                'storage_key' => $session->storageKey,
                'file_id' => $session->fileId,
                'create_time' => $this->dialect->formatTime($session->createTime),
                'update_time' => $this->dialect->formatTime($session->createTime),
                'expire_time' => $this->dialect->formatTime($session->expireTime),
            ]);
        } catch (\Throwable $error) {
            throw FileException::internal('上传会话写入失败', $error);
        }
    }

    public function find(string $sessionId): ?UploadSession
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT ' . self::TASK_COLUMNS . ' FROM sand_system_upload_task WHERE session_key = ?',
                [$sessionId],
            );
        } catch (\Throwable $error) {
            throw FileException::internal('上传会话读取失败', $error);
        }
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row, $this->chunks($sessionId));
    }

    public function save(UploadSession $session): void
    {
        try {
            $this->connection->transactional(function (Connection $connection) use ($session): void {
                $connection->update('sand_system_upload_task', [
                    'org_id' => $session->orgId,
                    'original_name' => $session->originalName,
                    'extension' => $session->extension,
                    'size_bytes' => $session->sizeBytes,
                    'chunk_size' => $session->chunkSize,
                    'chunk_count' => $session->chunkCount,
                    'sha256' => $session->sha256,
                    'state' => $session->state->value,
                    'uploader_id' => $session->uploaderId,
                    'visibility' => $session->visibility->value,
                    'storage_key' => $session->storageKey,
                    'file_id' => $session->fileId,
                    'update_time' => $this->dialect->formatTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
                    'expire_time' => $this->dialect->formatTime($session->expireTime),
                ], ['session_key' => $session->id]);
                foreach ($session->chunks as $chunk) {
                    $this->saveChunk($connection, $session->id, $chunk);
                }
            });
        } catch (\Throwable $error) {
            if ($error instanceof FileException) {
                throw $error;
            }

            throw FileException::internal('上传会话保存失败', $error);
        }
    }

    /** @return list<UploadSession> */
    public function expiredOpen(\DateTimeImmutable $now): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT ' . self::TASK_COLUMNS . ' FROM sand_system_upload_task'
                . " WHERE state = 'open' AND expire_time <= ?"
                . ' ORDER BY expire_time, session_key LIMIT 200',
                [$this->dialect->formatTime($now)],
            );
        } catch (\Throwable $error) {
            throw FileException::internal('过期上传会话读取失败', $error);
        }
        $sessions = [];
        foreach ($rows as $row) {
            $sessionKey = is_string($row['session_key'] ?? null) ? $row['session_key'] : '';
            $sessions[] = $this->hydrate($row, $this->chunks($sessionKey));
        }

        return $sessions;
    }

    /** @return array<int, UploadChunk> */
    private function chunks(string $sessionId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT chunk_index, size_bytes, sha256 FROM sand_system_upload_chunk'
            . ' WHERE session_key = ? ORDER BY chunk_index',
            [$sessionId],
        );
        $chunks = [];
        foreach ($rows as $row) {
            $index = is_numeric($row['chunk_index'] ?? null) ? (int) $row['chunk_index'] : -1;
            $size = is_numeric($row['size_bytes'] ?? null) ? (int) $row['size_bytes'] : 0;
            $sha256 = is_string($row['sha256'] ?? null) ? $row['sha256'] : '';
            if ($index >= 0 && $size > 0 && $sha256 !== '') {
                $chunks[$index] = new UploadChunk($index, $size, $sha256);
            }
        }

        return $chunks;
    }

    private function saveChunk(Connection $connection, string $sessionId, UploadChunk $chunk): void
    {
        $connection->executeStatement(
            'INSERT INTO sand_system_upload_chunk ('
            . ' session_key, chunk_index, size_bytes, sha256, create_time, update_time'
            . ' ) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) '
            . $this->dialect->upsertNothingClause(['session_key', 'chunk_index']),
            [$sessionId, $chunk->index, $chunk->sizeBytes, $chunk->sha256],
        );
        $row = $connection->fetchAssociative(
            'SELECT size_bytes, sha256 FROM sand_system_upload_chunk WHERE session_key = ? AND chunk_index = ?',
            [$sessionId, $chunk->index],
        );
        $size = is_array($row) && is_numeric($row['size_bytes'] ?? null) ? (int) $row['size_bytes'] : 0;
        $sha256 = is_array($row) && is_string($row['sha256'] ?? null) ? $row['sha256'] : '';
        if ($size !== $chunk->sizeBytes || !hash_equals($sha256, $chunk->sha256)) {
            throw FileException::invalid(['chunk' => ['相同序号的分片内容不一致']]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, UploadChunk> $chunks
     */
    private function hydrate(array $row, array $chunks): UploadSession
    {
        $state = UploadSessionState::tryFrom(is_string($row['state'] ?? null) ? $row['state'] : '');
        $visibility = FileVisibility::tryFrom(is_string($row['visibility'] ?? null) ? $row['visibility'] : '');
        $createTime = is_string($row['create_time'] ?? null) ? new \DateTimeImmutable($row['create_time']) : null;
        $expireTime = is_string($row['expire_time'] ?? null) ? new \DateTimeImmutable($row['expire_time']) : null;
        if (!$state instanceof UploadSessionState || !$visibility instanceof FileVisibility || !$createTime instanceof \DateTimeImmutable || !$expireTime instanceof \DateTimeImmutable) {
            throw FileException::internal('上传会话账本损坏');
        }

        return new UploadSession(
            id: is_string($row['session_key'] ?? null) ? $row['session_key'] : '',
            orgId: is_numeric($row['org_id'] ?? null) ? (int) $row['org_id'] : 0,
            originalName: is_string($row['original_name'] ?? null) ? $row['original_name'] : '',
            extension: is_string($row['extension'] ?? null) ? $row['extension'] : '',
            sizeBytes: is_numeric($row['size_bytes'] ?? null) ? (int) $row['size_bytes'] : 0,
            chunkSize: is_numeric($row['chunk_size'] ?? null) ? (int) $row['chunk_size'] : 0,
            chunkCount: is_numeric($row['chunk_count'] ?? null) ? (int) $row['chunk_count'] : 0,
            sha256: is_string($row['sha256'] ?? null) ? $row['sha256'] : '',
            state: $state,
            chunks: $chunks,
            createTime: $createTime,
            expireTime: $expireTime,
            uploaderId: is_numeric($row['uploader_id'] ?? null) ? (int) $row['uploader_id'] : 0,
            visibility: $visibility,
            storageKey: is_string($row['storage_key'] ?? null) ? $row['storage_key'] : null,
            fileId: is_numeric($row['file_id'] ?? null) ? (int) $row['file_id'] : null,
        );
    }
}
