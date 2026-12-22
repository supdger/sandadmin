<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 单次多命名空间迁移回执：显式区分 PG 事务回滚与 MySQL DDL 隐式提交产生的未确认残留。
 */
final readonly class MigrationReceipt
{
    /**
     * @param list<string> $appliedVersions
     * @param list<OwnershipRecord> $ownedObjects
     */
    public function __construct(
        public string $namespace,
        public string $batchId,
        public string $driver,
        public bool $succeeded,
        public array $appliedVersions = [],
        public array $ownedObjects = [],
        public bool $rolledBack = false,
        public bool $unconfirmedResidue = false,
        public ?string $errorCode = null,
        public ?string $detail = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $objects = [];
        foreach ($this->ownedObjects as $entry) {
            $objects[] = $entry->toArray();
        }

        return [
            'namespace' => $this->namespace,
            'batch_id' => $this->batchId,
            'driver' => $this->driver,
            'succeeded' => $this->succeeded,
            'applied_versions' => $this->appliedVersions,
            'owned_objects' => $objects,
            'rolled_back' => $this->rolledBack,
            'unconfirmed_residue' => $this->unconfirmedResidue,
            'error_code' => $this->errorCode,
            'detail' => $this->detail,
        ];
    }
}
