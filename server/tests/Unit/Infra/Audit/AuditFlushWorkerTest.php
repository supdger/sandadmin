<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditEventBuffer;
use Sandadmin\Infra\Audit\AuditFlushWorker;
use Sandadmin\Tests\Support\AuditFixture;
use Sandadmin\Tests\Support\ManualTicker;
use Sandadmin\Tests\Support\RecordingAuditSink;

final class AuditFlushWorkerTest extends TestCase
{
    public function testTimerFlushesBufferedEvents(): void
    {
        $sink = new RecordingAuditSink();
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $ticker = new ManualTicker();
        $worker = new AuditFlushWorker($buffer, $ticker, 1.0);
        $worker->onWorkerStart(new \stdClass());
        $buffer->append(AuditFixture::event('100000000000000001'));

        $ticker->advance(1.0);

        self::assertSame(1, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
    }

    public function testGracefulStopFlushesAllPendingEvents(): void
    {
        $sink = new RecordingAuditSink();
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $worker = new AuditFlushWorker($buffer, new ManualTicker(), 1.0);
        $buffer->append(AuditFixture::event('100000000000000001'));
        $buffer->append(AuditFixture::event('100000000000000002'));

        $worker->onWorkerStop(new \stdClass());

        self::assertSame(2, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
    }

    public function testShutdownSweepCatchesEventsFinishedAfterStopBegins(): void
    {
        $sink = new RecordingAuditSink();
        $sink->failNext = 1;
        $ticker = new ManualTicker();
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $worker = new AuditFlushWorker($buffer, $ticker, 1.0);
        $buffer->append(AuditFixture::event('100000000000000001'));

        $worker->beginShutdown();
        self::assertSame(1, $buffer->pendingCount());

        $ticker->advance(0.1);

        self::assertSame(1, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
    }

    public function testShutdownSweepStaysArmedWhenShutdownStartsEmpty(): void
    {
        $sink = new RecordingAuditSink();
        $ticker = new ManualTicker();
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $worker = new AuditFlushWorker($buffer, $ticker, 1.0);

        $worker->beginShutdown();
        $buffer->append(AuditFixture::event('100000000000000001'));
        $ticker->advance(0.1);

        self::assertSame(1, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
    }
}
