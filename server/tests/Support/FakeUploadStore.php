<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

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

    public function find(string $sessionId): ?UploadSession
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function save(UploadSession $session): void
    {
        $this->sessions[$session->id] = $session;
    }

    /** @return list<UploadSession> */
    public function expiredOpen(\DateTimeImmutable $now): array
    {
        $expired = [];
        foreach ($this->sessions as $session) {
            if ($session->state === UploadSessionState::Open && $session->isExpired($now)) {
                $expired[] = $session;
            }
        }

        return $expired;
    }
}
