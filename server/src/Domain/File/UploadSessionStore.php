<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/**
 * 上传会话持久化端口。生产实现必须落共享存储/数据库并支持多进程读写，
 * 禁止把会话进度放在单个常驻进程内存里。
 */
interface UploadSessionStore
{
    public function insert(UploadSession $session): void;

    public function find(string $sessionId): ?UploadSession;

    public function save(UploadSession $session): void;

    /** @return list<UploadSession> */
    public function expiredOpen(\DateTimeImmutable $now): array;
}
