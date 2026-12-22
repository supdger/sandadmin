<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * 生产数据库租约后端：直接复用已有 DatabaseLeaseLock，不另起平行租约表或机制。
 * 所有终态写入与发布切换都必须走 runInTransaction，使租约行锁覆盖到最后一次提交前复核。
 */
final class DatabaseLeaseBackend implements LeaseBackendInterface
{
    public function __construct(
        private readonly Connection $conn,
        private readonly DatabaseLeaseLock $leaseLock,
    ) {
    }

    public function acquire(LockResource $resource, int $ttlMs): ?DatabaseLease
    {
        return $this->leaseLock->acquire($resource, $ttlMs);
    }

    public function acquireAtomically(
        LockResource $resource,
        int $ttlMs,
        callable $beforeCommit,
        ?string $expectedOwnerId = null,
        ?int $expectedFenceToken = null,
    ): ?DatabaseLease {
        return $this->leaseLock->acquire(
            $resource,
            $ttlMs,
            $beforeCommit,
            $expectedOwnerId,
            $expectedFenceToken,
        );
    }

    public function runInTransaction(DatabaseLease $lease, callable $criticalSection): mixed
    {
        if ($this->conn->isTransactionActive()) {
            throw new LockUnavailable(
                'transaction_nested',
                '租约保护临界区必须拥有最终提交边界，禁止嵌在调用方外层事务内',
            );
        }

        $work = \Closure::fromCallable($criticalSection);
        $this->conn->beginTransaction();
        try {
            $this->leaseLock->guard($lease, $this->conn);
            $result = $work->__invoke($this->conn);
            $this->leaseLock->guard($lease, $this->conn);
        } catch (\Throwable $error) {
            $this->rollbackQuietly();
            throw $error;
        }

        try {
            $this->conn->commit();
        } catch (\Throwable $error) {
            $this->discardSession();
            throw new LockUnavailable('commit_unknown', '租约保护事务提交结果不明，已弃用物理会话', $error);
        }

        return $result;
    }

    public function renew(DatabaseLease $lease): DatabaseLease
    {
        return $this->leaseLock->renew($lease);
    }

    public function release(DatabaseLease $lease): void
    {
        $this->leaseLock->release($lease);
    }

    public function guard(DatabaseLease $lease, Connection $transaction): void
    {
        $this->leaseLock->guard($lease, $transaction);
    }

    private function rollbackQuietly(): void
    {
        try {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        } catch (\Throwable) {
            $this->discardSession();
        }
    }

    private function discardSession(): void
    {
        try {
            $this->conn->close();
        } catch (\Throwable) {
            // 已断开即达到弃用目的
        }
    }
}
