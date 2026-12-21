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

    /**
     * 核验租约当前是否仍由权威存储认可（供非 DBAL 事务阶段的失权快速检查）。
     *
     * @throws LockUnavailable
     */
    public function verify(DatabaseLease $lease): void;
}
