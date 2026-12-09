<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;
use Sandadmin\Infra\Audit\AuditStorageException;
use Sandadmin\Tests\Support\AuditFixture;

final class FailingAuditSinkTest extends TestCase
{
    public function testMovedFailureDoubleFailsFirstBatchThenDelegates(): void
    {
        $inner = new MemoryAuditSinkForFailureTest();
        $sink = new FailingAuditSinkForUnitTest($inner);
        $event = AuditFixture::event('100000000000000001');

        try {
            $sink->appendBatch([$event]);
            self::fail('首轮注入故障必须抛出');
        } catch (AuditStorageException) {
        }
        $sink->appendBatch([$event]);

        self::assertSame(1, $inner->batches);
    }
}

/** 单元测试专用故障注入器；集成测试改用真实数据库会话故障。 */
final class FailingAuditSinkForUnitTest implements AuditEventSinkInterface
{
    private bool $failed = false;

    public function __construct(private readonly AuditEventSinkInterface $inner)
    {
    }

    /** @param list<AuditEvent> $events */
    public function appendBatch(array $events): void
    {
        if (!$this->failed) {
            $this->failed = true;
            throw new AuditStorageException('注入的首轮审计投递故障');
        }
        $this->inner->appendBatch($events);
    }
}

final class MemoryAuditSinkForFailureTest implements AuditEventSinkInterface
{
    public int $batches = 0;

    /** @param list<AuditEvent> $events */
    public function appendBatch(array $events): void
    {
        $this->batches++;
    }
}
