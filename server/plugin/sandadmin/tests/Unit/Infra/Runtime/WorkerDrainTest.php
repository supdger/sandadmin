<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Infra\Runtime\WorkerDrain;
use Sandadmin\Infra\Stream\MemoryStreamMetrics;
use Sandadmin\Infra\Stream\SseStreamWriter;
use Sandadmin\Infra\Stream\StreamProfile;
use Sandadmin\Tests\Support\ManualTicker;
use Sandadmin\Tests\Support\MapPermissionProbe;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

final class WorkerDrainTest extends TestCase
{
    public function testSweepEndsIdleConnectionsButKeepsBusyConnection(): void
    {
        $ticker = new ManualTicker();
        $drain = new WorkerDrain($ticker, 30, null, static function (): void {
        });
        $worker = new Worker();
        $busyEnded = 0;
        $idleEnded = 0;
        $busyDestroyed = 0;
        $idleDestroyed = 0;
        $busy = $this->connection(11, $busyEnded, $busyDestroyed);
        $idle = $this->connection(12, $idleEnded, $idleDestroyed);
        $worker->connections = [11 => $busy, 12 => $idle];

        $drain->beginRequest($busy);
        self::assertSame(1, $drain->inFlightRequests());
        $drain->beginDrain($worker);
        $drain->beginDrain($worker);

        self::assertTrue($drain->isDraining());
        self::assertSame(0, $busyEnded);
        self::assertSame(1, $idleEnded);

        $drain->endRequest($busy);
        self::assertSame(0, $drain->inFlightRequests());
        $ticker->advance(0.1);
        self::assertSame(1, $busyEnded);

        $ticker->advance(30.0);
        self::assertSame(1, $busyDestroyed);
        self::assertSame(1, $idleDestroyed);
    }

    public function testSweepKeepsActiveSseConnection(): void
    {
        $ticker = new ManualTicker();
        $profile = StreamProfile::fromArray('web', []);
        $supervisor = new StreamSupervisor($profile, $ticker, new MemoryStreamMetrics());
        $streamEnded = 0;
        $streamDestroyed = 0;
        $streamConnection = $this->connection(21, $streamEnded, $streamDestroyed);
        $writer = new SseStreamWriter($streamConnection);
        $supervisor->open('dev-sse', 0, $writer, new MapPermissionProbe(['dev-sse' => 0]));
        $drain = new WorkerDrain($ticker, 30, $supervisor, static function (): void {
        });
        $worker = new Worker();
        $worker->connections = [21 => $streamConnection];

        $drain->beginDrain($worker);
        $ticker->advance(1.0);

        self::assertSame(0, $streamEnded);
        $ticker->advance(30.0);
        self::assertSame(1, $streamDestroyed);
    }

    public function testEndRequestNeverMakesCountNegative(): void
    {
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $ended = 0;
        $destroyed = 0;
        $connection = $this->connection(31, $ended, $destroyed);

        $drain->endRequest($connection);
        self::assertSame(0, $drain->inFlightRequests());
    }

    /** @param int $ended @param int $destroyed */
    private function connection(int $id, int &$ended, int &$destroyed): TcpConnection
    {
        $status = TcpConnection::STATUS_ESTABLISHED;
        $connection = $this->getMockBuilder(TcpConnection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['end', 'destroy', 'getStatus'])
            ->getMock();
        $connection->id = $id;
        $connection->method('getStatus')->willReturnCallback(static function () use (&$status): int {
            return $status;
        });
        $connection->method('end')->willReturnCallback(static function () use (&$status, &$ended): void {
            $ended++;
            $status = TcpConnection::STATUS_ENDING;
        });
        $connection->method('destroy')->willReturnCallback(static function () use (&$status, &$destroyed): void {
            $destroyed++;
            $status = TcpConnection::STATUS_CLOSED;
        });

        return $connection;
    }
}
