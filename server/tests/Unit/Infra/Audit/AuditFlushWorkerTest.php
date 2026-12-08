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
        self::assertTrue($worker->isDrained());
    }

    public function testBeginShutdownRetriesUntilBufferIsDrainedBeforeReturning(): void
    {
        $sink = new RecordingAuditSink();
        $sink->failNext = 1;
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $worker = new AuditFlushWorker(
            $buffer,
            new ManualTicker(),
            1.0,
            0.01,
            1.0,
            null,
            static function (float $seconds): void {
                unset($seconds);
            },
        );
        $buffer->append(AuditFixture::event('100000000000000001'));

        $worker->beginShutdown();

        self::assertSame(1, $sink->count());
        self::assertSame(0, $buffer->pendingCount());
        self::assertTrue($worker->isDrained());
    }

    public function testFailedShutdownDrainKeepsWaitingAndNeverDropsBufferedEvents(): void
    {
        $sink = new RecordingAuditSink();
        $sink->failNext = 100000;
        $logs = [];
        $sleeps = 0;
        $buffer = new AuditEventBuffer($sink, 10, 20);
        $worker = new AuditFlushWorker(
            $buffer,
            new ManualTicker(),
            1.0,
            0.001,
            0.001,
            static function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
            static function (float $seconds) use (&$sleeps): void {
                unset($seconds);
                $sleeps++;
                usleep(2000);
                if ($sleeps >= 2) {
                    throw new \RuntimeException('测试主动截断无限等待循环');
                }
            },
        );
        $buffer->append(AuditFixture::event('100000000000000001'));

        try {
            $worker->beginShutdown();
            self::fail('排空失败时不许主动返回');
        } catch (\RuntimeException $exception) {
            self::assertSame('测试主动截断无限等待循环', $exception->getMessage());
        }

        self::assertSame(1, $buffer->pendingCount());
        self::assertSame(0, $sink->count());
        self::assertContains('audit shutdown drain still pending=1', $logs);
    }
}
