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

    /**
     * 在同一组织串行化边界内复核在途配额并写入会话；
     * 并发初始化不能让组织或上传人总量越过上限。
     */
    public function insertWithinQuota(
        UploadSession $session,
        int $userInflightBytes,
        int $orgInflightBytes,
        \DateTimeImmutable $now,
    ): void;

    public function find(int $orgId, string $sessionId): ?UploadSession;

    /**
     * 条件保存会话。expectedCurrent 非空时，共享账本当前状态必须仍是它；
     * 并发已经转入其他状态时拒绝，绝不覆盖终态。
     */
    public function save(UploadSession $session, ?UploadSessionState $expectedCurrent = null): void;

    /** @return array{user: int, org: int} 未过期 open 会话声明的在途字节总量 */
    public function inflightBytes(int $orgId, int $uploaderId, \DateTimeImmutable $now): array;

    /** @return list<UploadSession> */
    public function expiredOpen(int $orgId, \DateTimeImmutable $now, int $limit = 100): array;

    /** @return list<UploadSession> 已进入终态且账本仍留有分片行的会话 */
    public function terminalWithChunks(int $orgId, int $limit = 100): array;

    /** 对象回收成功后删除分片到账行；行保留即代表下一轮仍需回收。 */
    public function removeChunk(int $orgId, string $sessionId, int $index): void;
}
