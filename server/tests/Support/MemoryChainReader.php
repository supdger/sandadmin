<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Audit\AuditChainHead;
use Sandadmin\Domain\Audit\AuditChainReaderInterface;
use Sandadmin\Domain\Audit\AuditConsistentReaderInterface;
use Sandadmin\Domain\Audit\AuditChainRecord;

final class MemoryChainReader implements AuditChainReaderInterface, AuditConsistentReaderInterface
{
    /** @param list<AuditChainRecord> $records */
    public function __construct(
        private readonly array $records,
        private readonly AuditChainHead $head,
    ) {
    }


    public function consistentRead(\Closure $read): mixed
    {
        return $read->__invoke();
    }

    public function chainRecords(string $chainKey, int $afterSequence = 0, ?int $throughSequence = null, int $limit = 500): array
    {
        unset($chainKey);
        $records = [];
        foreach ($this->records as $record) {
            if ($record->sequence <= $afterSequence || ($throughSequence !== null && $record->sequence > $throughSequence)) {
                continue;
            }
            $records[] = $record;
            if (count($records) >= $limit) {
                break;
            }
        }

        return $records;
    }

    public function hasChainEventAfter(string $chainKey, int $sequence): bool
    {
        unset($chainKey);
        foreach ($this->records as $record) {
            if ($record->sequence > $sequence) {
                return true;
            }
        }

        return false;
    }

    public function chainHead(string $chainKey): AuditChainHead
    {
        unset($chainKey);

        return $this->head;
    }
}
