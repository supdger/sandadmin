<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * 数据库租约后端契约：生产由 DatabaseLeaseBackend 委托给 DatabaseLeaseLock，
 * 单元并发与故障测试可通过受控实现验证租约失效、续租与 fencing 语义。
 */
interface LeaseBackendInterface
{
    /**
     * 尝试领取租约；已被未过期持有人占用时返回 null（已知忙，不排队）。
     *
     * @throws LockUnavailable
     */
    public function acquire(LockResource $resource, int $ttlMs): ?DatabaseLease;

    /**
     * 在同一权威事务内领取租约并执行绑定写入；任一步失败必须整体回滚或明确补偿，
     * 调用方看到的只能是「租约 + 绑定」同时成立或同时不成立。
     * 接管场景传入期望旧 owner/fence；不匹配时抛 LockUnavailable，不得抢占他人新租约。
     *
     * @param callable(DatabaseLease, Connection): void $beforeCommit 生产实现必须传活跃授予事务连接
     * @throws LockUnavailable
     */
    public function acquireAtomically(
        LockResource $resource,
        int $ttlMs,
        callable $beforeCommit,
        ?string $expectedOwnerId = null,
        ?int $expectedFenceToken = null,
    ): ?DatabaseLease;

    /**
     * 在租约保护事务内执行业务临界区：进入后先 SELECT ... FOR UPDATE 核验三件套与未过期，
     * 业务写完成后、提交前再次核验；任一失权立即回滚并抛 LockUnavailable。
     * 事务必须由后端拥有，调用时已有外层事务则拒绝，避免把最终提交前复核责任推给调用方。
     *
     * @template T
     * @param callable(Connection): T $criticalSection
     * @return T
     * @throws LockUnavailable
     */
    public function runInTransaction(DatabaseLease $lease, callable $criticalSection): mixed;

    /**
     * 续租：匹配三件套且未过期才延长；过期或易主抛 LockUnavailable。
     *
     * @throws LockUnavailable
     */
    public function renew(DatabaseLease $lease): DatabaseLease;

    /**
     * 释放：仅当三件套匹配时释放，绝不清他人租约；fence 单调不倒退。
     *
     * @throws LockUnavailable
     */
    public function release(DatabaseLease $lease): void;

    /**
     * 同库活跃事务内的权威 fencing 核验（写前与提交前调用）。
     *
     * @throws LockUnavailable
     */
    public function guard(DatabaseLease $lease, Connection $transaction): void;
}
