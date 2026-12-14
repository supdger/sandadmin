<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\File\UploadSessionState;
use Sandadmin\Domain\File\UploadSessionStore;

/** 内存版上传会话账本：模拟共享存储语义，不带进程私有快捷路径。 */
final class FakeUploadStore implements UploadSessionStore
{
    /** @var array<string, UploadSession> */
    private array $sessions = [];

    public function insert(UploadSession $session): void
    {
        $this->sessions[$session->id] = $session;
    }

    public function insertWithinQuota(
        UploadSession $session,
        int $userInflightBytes,
        int $orgInflightBytes,
        \DateTimeImmutable $now,
    ): void {
        $inflight = $this->inflightBytes($session->orgId, $session->uploaderId, $now);
        if ($inflight['user'] + $session->sizeBytes > $userInflightBytes
            || $inflight['org'] + $session->sizeBytes > $orgInflightBytes
        ) {
            throw FileException::tooLarge();
        }
        $this->insert($session);
    }

    public function find(int $orgId, string $sessionId): ?UploadSession
    {
        $session = $this->sessions[$sessionId] ?? null;

        return $session instanceof UploadSession && $session->orgId === $orgId ? $session : null;
    }

    public function save(UploadSession $session, ?UploadSessionState $expectedCurrent = null): void
    {
        $current = $this->sessions[$session->id] ?? null;
        if ($expectedCurrent !== null && (!$current instanceof UploadSession || $current->state !== $expectedCurrent)) {
            throw FileException::invalid(['upload_session' => ['上传会话状态已变化，请刷新后重试']]);
        }
        if ($current instanceof UploadSession && !$current->state->acceptsChunks()) {
            throw FileException::invalid(['upload_session' => ['上传会话已进入终态，不能改写']]);
        }
        $this->sessions[$session->id] = $session;
    }

    /** @return array{user: int, org: int} */
    public function inflightBytes(int $orgId, int $uploaderId, \DateTimeImmutable $now): array
    {
        $user = 0;
        $org = 0;
        foreach ($this->sessions as $session) {
            if ($session->state !== UploadSessionState::Open || $session->isExpired($now)) {
                continue;
            }
            if ($session->orgId === $orgId) {
                $org += $session->sizeBytes;
                if ($session->uploaderId === $uploaderId) {
                    $user += $session->sizeBytes;
                }
            }
        }

        return ['user' => $user, 'org' => $org];
    }

    public function terminalWithChunks(int $orgId, int $limit = 100): array
    {
        $terminal = [];
        foreach ($this->sessions as $session) {
            if ($session->orgId === $orgId && $session->state !== UploadSessionState::Open && $session->chunks !== []) {
                $terminal[] = $session;
                if (count($terminal) >= max(1, min(500, $limit))) {
                    break;
                }
            }
        }

        return $terminal;
    }

    public function removeChunk(int $orgId, string $sessionId, int $index): void
    {
        $session = $this->sessions[$sessionId] ?? null;
        if (!$session instanceof UploadSession || $session->orgId !== $orgId) {
            return;
        }
        $chunks = $session->chunks;
        unset($chunks[$index]);
        $this->sessions[$sessionId] = new UploadSession(
            id: $session->id,
            orgId: $session->orgId,
            originalName: $session->originalName,
            extension: $session->extension,
            sizeBytes: $session->sizeBytes,
            chunkSize: $session->chunkSize,
            chunkCount: $session->chunkCount,
            sha256: $session->sha256,
            state: $session->state,
            chunks: $chunks,
            createTime: $session->createTime,
            expireTime: $session->expireTime,
            uploaderId: $session->uploaderId,
            visibility: $session->visibility,
            storageKey: $session->storageKey,
            fileId: $session->fileId,
        );
    }

    /** @return list<UploadSession> */
    public function expiredOpen(int $orgId, \DateTimeImmutable $now, int $limit = 100): array
    {
        $expired = [];
        foreach ($this->sessions as $session) {
            if ($session->orgId === $orgId && $session->state === UploadSessionState::Open && $session->isExpired($now)) {
                $expired[] = $session;
                if (count($expired) >= $limit) {
                    break;
                }
            }
        }

        return $expired;
    }
}
