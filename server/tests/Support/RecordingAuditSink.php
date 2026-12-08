<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;

/** 记录批次形状的内存 sink；failNext 可模拟刷盘故障。 */
final class RecordingAuditSink implements AuditEventSinkInterface
{
    /** @var list<list<AuditEvent>> */
    public array $batches = [];

    public int $failNext = 0;

    public function appendBatch(array $events): void
    {
        if ($this->failNext > 0) {
            $this->failNext--;
            throw new \RuntimeException('模拟审计写库失败');
        }
        $this->batches[] = $events;
    }

    public function count(): int
    {
        return array_sum(array_map(count(...), $this->batches));
    }
}
