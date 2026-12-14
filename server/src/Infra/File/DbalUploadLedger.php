<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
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
 * 会话行先在事务内加行锁复核当前状态，再写入下一状态；晚到的并发请求不能覆盖终态。
 */
final readonly class DbalUploadLedger implements UploadSessionStore
{
    private SqlDialect $dialect;

    public function __construct(private Connection $connection)
    {
        $this->dialect = SqlDialect::fromConnection($connection);
    }

    public function insert(UploadSession $session): void
    {
        try {
            $this->insertRow($this->connection, $session);
        } catch (\Throwable $error) {
            if ($error instanceof FileException) {
                throw $error;
            }

            throw FileException::internal('上传会话写入失败', $error);
        }
    }

    public function insertWithinQuota(
        UploadSession $session,
        int $userInflightBytes,
        int $orgInflightBytes,
        \DateTimeImmutable $now,
    ): void {
        $mysqlLock = false;
        try {
            if ($this->dialect->isMysql()) {
                $this->acquireMysqlOrgLock($session->orgId);
                $mysqlLock = true;
            }
            $this->connection->transactional(function (Connection $connection) use (
                $session,
                $userInflightBytes,
                $orgInflightBytes,
                $now,
            ): void {
                if ($this->dialect->isPostgresql()) {
                    $connection->executeStatement(
                        'SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text), 0))',
                        ['sandadmin_upload_org_' . $session->orgId],
                    );
                }
                $inflight = $this->inflightBytesOn($connection, $session->orgId, $session->uploaderId, $now);
                if ($inflight['user'] + $session->sizeBytes > $userInflightBytes
                    || $inflight['org'] + $session->sizeBytes > $orgInflightBytes
                ) {
                    throw FileException::tooLarge();
                }
                $this->insertRow($connection, $session);
            });
        } catch (\Throwable $error) {
            if ($error instanceof FileException) {
                throw $error;
            }

            throw FileException::internal('上传会话写入失败', $error);
        } finally {
            if ($mysqlLock) {
                $this->releaseMysqlOrgLock($session->orgId);
            }
        }
    }

    public function find(int $orgId, string $sessionId): ?UploadSession
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT session_key, org_id, original_name, extension, size_bytes, chunk_size, chunk_count, sha256, state, uploader_id, visibility, storage_key, file_id, create_time, expire_time FROM sand_system_upload_task WHERE session_key = ? AND org_id = ?',
                [$sessionId, $orgId],
            );
        } catch (\Throwable $error) {
            throw FileException::internal('上传会话读取失败', $error);
        }
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row, $this->chunks($sessionId));
    }

    public function save(UploadSession $session, ?UploadSessionState $expectedCurrent = null): void
    {
        try {
            $this->connection->transactional(function (Connection $connection) use ($session, $expectedCurrent): void {
                $row = $connection->fetchAssociative(
                    'SELECT state FROM sand_system_upload_task WHERE session_key = ? AND org_id = ? FOR UPDATE',
                    [$session->id, $session->orgId],
                );
                if (!is_array($row)) {
                    throw FileException::notFound();
                }
                $current = UploadSessionState::tryFrom(is_string($row['state'] ?? null) ? $row['state'] : '');
                if ($expectedCurrent !== null && $current !== $expectedCurrent) {
                    throw FileException::invalid(['upload_session' => ['上传会话状态已变化，请刷新后重试']]);
                }
                if ($current instanceof UploadSessionState && !$current->acceptsChunks()) {
                    throw FileException::invalid(['upload_session' => ['上传会话已进入终态，不能改写']]);
                }

                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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
                    'update_time' => $this->dialect->formatTime($now),
                    'complete_time' => $session->state === UploadSessionState::Completed ? $this->dialect->formatTime($now) : null,
                    'abort_time' => in_array($session->state, [UploadSessionState::Aborted, UploadSessionState::Expired], true)
                        ? $this->dialect->formatTime($now)
                        : null,
                    'expire_time' => $this->dialect->formatTime($session->expireTime),
                ], ['session_key' => $session->id, 'org_id' => $session->orgId]);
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

    /** @return array{user: int, org: int} */
    public function inflightBytes(int $orgId, int $uploaderId, \DateTimeImmutable $now): array
    {
        try {
            return $this->inflightBytesOn($this->connection, $orgId, $uploaderId, $now);
        } catch (\Throwable $error) {
            if ($error instanceof FileException) {
                throw $error;
            }

            throw FileException::internal('上传在途配额读取失败', $error);
        }
    }

    /** @return list<UploadSession> */
    public function expiredOpen(int $orgId, \DateTimeImmutable $now, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        try {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT session_key, org_id, original_name, extension, size_bytes, chunk_size, chunk_count, sha256, state, uploader_id, visibility, storage_key, file_id, create_time, expire_time FROM sand_system_upload_task WHERE org_id = ? AND state = 'open' AND expire_time <= ? ORDER BY expire_time, session_key LIMIT ?",
                [$orgId, $this->dialect->formatTime($now), $limit],
                [2 => ParameterType::INTEGER],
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

    /** @return list<UploadSession> */
    public function terminalWithChunks(int $orgId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        try {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT session_key, org_id, original_name, extension, size_bytes, chunk_size, chunk_count, sha256, state, uploader_id, visibility, storage_key, file_id, create_time, expire_time FROM sand_system_upload_task WHERE org_id = ? AND state IN ('completed', 'aborted', 'expired') AND EXISTS (SELECT 1 FROM sand_system_upload_chunk WHERE sand_system_upload_chunk.session_key = sand_system_upload_task.session_key) ORDER BY expire_time, session_key LIMIT ?",
                [$orgId, $limit],
                [1 => ParameterType::INTEGER],
            );
        } catch (\Throwable $error) {
            throw FileException::internal('待回收上传分片读取失败', $error);
        }
        $sessions = [];
        foreach ($rows as $row) {
            $sessionKey = is_string($row['session_key'] ?? null) ? $row['session_key'] : '';
            $sessions[] = $this->hydrate($row, $this->chunks($sessionKey));
        }

        return $sessions;
    }

    public function removeChunk(int $orgId, string $sessionId, int $index): void
    {
        try {
            $owned = $this->connection->fetchOne(
                'SELECT 1 FROM sand_system_upload_task WHERE session_key = ? AND org_id = ?',
                [$sessionId, $orgId],
            );
            if (!is_numeric($owned)) {
                return;
            }
            $this->connection->delete('sand_system_upload_chunk', [
                'session_key' => $sessionId,
                'chunk_index' => $index,
            ]);
        } catch (\Throwable $error) {
            throw FileException::internal('上传分片到账行删除失败', $error);
        }
    }

    private function insertRow(Connection $connection, UploadSession $session): void
    {
        $connection->insert('sand_system_upload_task', [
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
    }

    /** @return array{user: int, org: int} */
    private function inflightBytesOn(Connection $connection, int $orgId, int $uploaderId, \DateTimeImmutable $now): array
    {
        $user = $connection->fetchOne(
            "SELECT COALESCE(SUM(size_bytes), 0) FROM sand_system_upload_task
             WHERE org_id = ? AND uploader_id = ? AND state = 'open' AND expire_time > ?",
            [$orgId, $uploaderId, $this->dialect->formatTime($now)],
        );
        $org = $connection->fetchOne(
            "SELECT COALESCE(SUM(size_bytes), 0) FROM sand_system_upload_task
             WHERE org_id = ? AND state = 'open' AND expire_time > ?",
            [$orgId, $this->dialect->formatTime($now)],
        );

        return [
            'user' => is_numeric($user) ? (int) $user : 0,
            'org' => is_numeric($org) ? (int) $org : 0,
        ];
    }

    private function acquireMysqlOrgLock(int $orgId): void
    {
        $locked = $this->connection->fetchOne(
            'SELECT GET_LOCK(?, 5)',
            ['sandadmin_upload_org_' . $orgId],
        );
        if (!is_numeric($locked) || (int) $locked !== 1) {
            throw FileException::internal('上传配额串行锁获取失败');
        }
    }

    private function releaseMysqlOrgLock(int $orgId): void
    {
        try {
            $this->connection->fetchOne(
                'SELECT RELEASE_LOCK(?)',
                ['sandadmin_upload_org_' . $orgId],
            );
        } catch (\Throwable $error) {
            error_log('上传配额串行锁释放失败 ' . $error::class . ': ' . $error->getMessage());
        }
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
        if ($this->dialect->isMysql()) {
            $connection->executeStatement(
                'INSERT INTO sand_system_upload_chunk (session_key, chunk_index, size_bytes, sha256, create_time, update_time) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE session_key = session_key',
                [$sessionId, $chunk->index, $chunk->sizeBytes, $chunk->sha256],
            );
        } else {
            $connection->executeStatement(
                'INSERT INTO sand_system_upload_chunk (session_key, chunk_index, size_bytes, sha256, create_time, update_time) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) ON CONFLICT (session_key, chunk_index) DO NOTHING',
                [$sessionId, $chunk->index, $chunk->sizeBytes, $chunk->sha256],
            );
        }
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
        $createTime = is_string($row['create_time'] ?? null) ? new \DateTimeImmutable($row['create_time'], new \DateTimeZone('UTC')) : null;
        $expireTime = is_string($row['expire_time'] ?? null) ? new \DateTimeImmutable($row['expire_time'], new \DateTimeZone('UTC')) : null;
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
