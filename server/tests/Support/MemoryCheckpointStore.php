<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Audit\AuditChainCheckpoint;
use Sandadmin\Domain\Audit\AuditCheckpointStoreInterface;

final class MemoryCheckpointStore implements AuditCheckpointStoreInterface
{
    private ?AuditChainCheckpoint $checkpoint = null;

    public function checkpoint(string $chainKey): ?AuditChainCheckpoint
    {
        unset($chainKey);

        return $this->checkpoint;
    }

    public function saveCheckpoint(AuditChainCheckpoint $checkpoint): void
    {
        $this->checkpoint = $checkpoint;
    }
}
