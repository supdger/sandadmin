<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\RedisResilientClient;

/** Redis 扩展报出的 socket 读写错误也是连接类失败，必须允许重建连接。 */
final class RedisResilientClientTest extends TestCase
{
    public function testSocketErrorsAreConnectionFailures(): void
    {
        $client = new RedisResilientClient('127.0.0.1', 6379);
        $method = new \ReflectionMethod(RedisResilientClient::class, 'isConnectionFailure');

        self::assertTrue($method->invoke($client, new \RedisException('socket error on read socket')));
        self::assertTrue($method->invoke($client, new \RedisException('socket error on write socket')));
        self::assertFalse($method->invoke($client, new \RedisException('ERR unknown command')));
    }
}
