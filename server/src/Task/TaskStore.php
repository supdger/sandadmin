<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

interface TaskStore
{
    public function insert(TaskRun $task): void;

    public function findByPublicId(string $publicId): ?TaskRun;

    public function findByIdempotencyKey(string $type, string $idempotencyKey): ?TaskRun;

    /**
     * 认领一个可执行任务：queued，或 running 但租约已过期（执行者失联后回收）。
     * 领取即 attempt+1 并写入租约；超过 maxAttempts 的记录直接判失败。
     */
    public function claimNext(string $workerId, \DateTimeImmutable $now, TaskClaimPolicy $policy): ?TaskRun;

    /**
     * 执行中心跳：刷新阶段/进度并续租。租约已易主或任务已结束时报错。
     */
    public function reportProgress(string $publicId, string $leaseToken, string $stage, int $progress, \DateTimeImmutable $now, int $leaseSeconds): void;

    /**
     * @param array<string, mixed>|null $result
     */
    public function markSucceeded(string $publicId, string $leaseToken, ?array $result, \DateTimeImmutable $now): void;

    public function markFailed(string $publicId, string $leaseToken, string $errorCode, string $errorMessage, \DateTimeImmutable $now): void;

    /** 本次尝试失败但未耗尽次数：归还队列并按 retryTime 延迟可见。 */
    public function markRetry(string $publicId, string $leaseToken, string $errorCode, string $errorMessage, \DateTimeImmutable $now, \DateTimeImmutable $retryTime): void;

    /** 重试耗尽后进入逻辑死信队列；死信仍是 failed 终态，可查询与人工重放。 */
    public function markDead(string $publicId, string $leaseToken, string $errorCode, string $errorMessage, \DateTimeImmutable $now): void;

    /** 优雅停机时由租约持有者主动归还任务；租约已易主时报错。 */
    public function releaseLease(string $publicId, string $leaseToken, \DateTimeImmutable $now): void;

    /** 死信队列分页；实现口径是 failed 终态记录。 */
    public function searchDead(int $page, int $pageSize): TaskPage;

    /** 单条死信重放：重置尝试次数并重新排队；非死信返回 false。 */
    public function replayDead(string $publicId, \DateTimeImmutable $now): bool;

    /**
     * 批量死信重放，返回实际重放条数；不存在的编号跳过。
     *
     * @param list<string> $publicIds
     */
    public function replayDeadMany(array $publicIds, \DateTimeImmutable $now): int;

    public function search(?int $createdBy, ?string $type, ?string $state, int $page, int $pageSize): TaskPage;
}
