<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiUsageRecord;
use Sandadmin\Domain\Ai\AiUsageRecorder;

final class MemoryUsageRecorder implements AiUsageRecorder
{
    /** @var list<AiUsageRecord> */
    private array $records = [];

    public function record(AiUsageRecord $record): void
    {
        $this->records[] = $record;
    }

    /** @return list<AiUsageRecord> */
    public function records(): array
    {
        return $this->records;
    }
}
