<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditEventBuffer;
use Sandadmin\Domain\Audit\AuditFlushException;
use Sandadmin\Tests\Support\AuditFixture;
use Sandadmin\Tests\Support\RecordingAuditSink;

final class AuditEventBufferTest extends TestCase
{
    public function testBatchSizeTriggersFlushWithoutLosingOrder(): void
    {
        $sink = new RecordingAuditSink();
        $buffer = new AuditEventBuffer($sink, 2, 10);

        $buffer->append(AuditFixture::event('100000000000000001'));
        self::assertSame(1, $buffer->pendingCount());
        $buffer->append(AuditFixture::event('100000000000000002'));

        self::assertSame(0, $buffer->pendingCount());
        self::assertCount(1, $sink->batches);
        self::assertSame('100000000000000001', $sink->batches[0][0]->id);
        self::assertSame('100000000000000002', $sink->batches[0][1]->id);
    }

    public function testManualFlushWritesRemainder(): void
    {
        $sink = new RecordingAuditSink();
        $buffer = new AuditEventBuffer($sink, 2, 10);
        $buffer->append(AuditFixture::event('100000000000000001'));

        self::assertSame(1, $buffer->flush());
        self::assertSame(1, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
    }

    public function testFlushFailureRetainsEventsForRetry(): void
    {
        $sink = new RecordingAuditSink();
        $sink->failNext = 1;
        $buffer = new AuditEventBuffer($sink, 10, 10);
        $buffer->append(AuditFixture::event('100000000000000001'));
        $buffer->append(AuditFixture::event('100000000000000002'));

        try {
            $buffer->flush();
            self::fail('首次刷盘应按夹具失败');
        } catch (AuditFlushException) {
            self::assertSame(2, $buffer->pendingCount());
        }

        self::assertSame(2, $buffer->flush());
        self::assertSame(2, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
    }

    public function testBufferNeverDropsEventsSilentlyWhenFull(): void
    {
        $sink = new RecordingAuditSink();
        $sink->failNext = 1;
        $buffer = new AuditEventBuffer($sink, 2, 2);
        $buffer->append(AuditFixture::event('100000000000000001'));
        try {
            $buffer->append(AuditFixture::event('100000000000000002'));
            self::fail('第二条触发的刷盘应按夹具失败');
        } catch (AuditFlushException) {
            self::assertSame(2, $buffer->pendingCount());
        }

        $this->expectException(\Sandadmin\Domain\Audit\AuditBufferFullException::class);
        $buffer->append(AuditFixture::event('100000000000000003'));
    }

    public function testByteLimitFlushesFirstAndAccountsForFreedBytes(): void
    {
        $sink = new RecordingAuditSink();
        $event = AuditFixture::event('100000000000000001');
        $singleBytes = strlen(\Sandadmin\Domain\Audit\AuditCanonicalJson::encode($event->canonicalPayload())) + 1024;
        $buffer = new AuditEventBuffer($sink, 100, 100, $singleBytes * 2);

        $buffer->append($event);
        $buffer->append(AuditFixture::event('100000000000000002'));
        self::assertSame(2, $buffer->pendingCount());
        self::assertSame($singleBytes * 2, $buffer->pendingBytes());

        $buffer->append(AuditFixture::event('100000000000000003'));

        self::assertSame(2, $sink->count());
        self::assertSame(1, $buffer->pendingCount());
        self::assertSame($singleBytes, $buffer->pendingBytes());
    }

    public function testByteLimitRejectsOversizedBacklogWithoutDroppingIt(): void
    {
        $sink = new RecordingAuditSink();
        $sink->failNext = 100;
        $event = AuditFixture::event('100000000000000001');
        $singleBytes = strlen(\Sandadmin\Domain\Audit\AuditCanonicalJson::encode($event->canonicalPayload())) + 1024;
        $buffer = new AuditEventBuffer($sink, 100, 100, $singleBytes + 1);
        $buffer->append($event);

        $this->expectException(\Sandadmin\Domain\Audit\AuditFlushException::class);
        $buffer->append(AuditFixture::event('100000000000000002'));
    }
}
