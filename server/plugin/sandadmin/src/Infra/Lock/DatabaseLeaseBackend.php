<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * 生产数据库租约后端：直接复用已有 DatabaseLeaseLock，不另起平行租约表或机制。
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

    public function verify(DatabaseLease $lease): void
    {
        if ($this->conn->isTransactionActive()) {
            $this->leaseLock->guard($lease, $this->conn);

            return;
        }
        $this->conn->beginTransaction();
        try {
            $this->leaseLock->guard($lease, $this->conn);
        } finally {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
        }
    }
}
