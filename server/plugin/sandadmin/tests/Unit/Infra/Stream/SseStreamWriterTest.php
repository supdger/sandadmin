<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Stream;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Stream\SseStreamWriter;
use Workerman\Connection\TcpConnection;

final class SseStreamWriterTest extends TestCase
{
    public function testConnectionIdReturnsUnderlyingTcpConnectionId(): void
    {
        $connection = $this->getMockBuilder(TcpConnection::class)->disableOriginalConstructor()->getMock();
        $connection->id = 42;
        $writer = new SseStreamWriter($connection);

        self::assertSame(42, $writer->connectionId());
    }
}
