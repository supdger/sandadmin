<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use app\process\Http;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Webman\Config;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

/** HTTP 停机/重载钩子不依赖审计存储；审计 relay 是独立进程。 */
final class HttpDrainTest extends TestCase
{
    public function testWorkerStopStartsDrainWithoutAuditStorage(): void
    {
        $this->assertHookStartsDrain('stop');
    }

    public function testWorkerReloadStartsDrainWithoutAuditStorage(): void
    {
        $this->assertHookStartsDrain('reload');
    }

    private function assertHookStartsDrain(string $hook): void
    {
        Config::load(dirname(__DIR__, 2) . '/Fixture/webman-config');
        try {
            $http = new Http(\support\Request::class, new NullLogger(), __DIR__, __DIR__);
            $worker = new Worker();
            $ended = 0;
            $destroyed = 0;
            $connection = $this->createConnection(41, $ended, $destroyed);
            $worker->connections = [41 => $connection];

            if ($hook === 'stop') {
                $http->onWorkerStop($worker);
            } else {
                $http->onWorkerReload($worker);
            }

            self::assertSame(1, $ended);
            self::assertSame(0, $destroyed);
        } finally {
            Config::clear();
        }
    }

    /** @param int $ended @param int $destroyed */
    private function createConnection(int $id, int &$ended, int &$destroyed): TcpConnection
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
