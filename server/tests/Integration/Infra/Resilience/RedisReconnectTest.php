<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Resilience;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\RedisResilientClient;

/** 真实 Redis 断连演练：由服务端 CLIENT KILL 断开业务连接，再验证重连恢复。 */
final class RedisReconnectTest extends TestCase
{
    public function testServerKilledClientReconnects(): void
    {
        if (!extension_loaded('redis')) {
            throw new \RuntimeException('Redis 故障演练需要 ext-redis');
        }
        [$host, $port, $password, $database] = self::redisConfig();
        $client = new RedisResilientClient($host, $port, $password, $database, 1.0);
        $key = 'sandadmin:resilience:' . bin2hex(random_bytes(8));
        self::assertTrue($client->set($key, 'before'));
        self::assertTrue($client->ping());
        $clientId = $client->clientId();
        self::assertGreaterThan(0, $clientId);

        $admin = new \Redis();
        self::assertTrue($admin->connect($host, $port, 1.0));
        if ($password !== '') {
            self::assertTrue($admin->auth($password));
        }
        $killed = $admin->rawCommand('CLIENT', 'KILL', 'ID', (string) $clientId);
        self::assertNotFalse($killed);

        self::assertTrue($client->ping());
        self::assertSame('before', $client->get($key));
        $admin->del($key);
        $admin->close();
    }

    /** @return array{0: string, 1: int, 2: string, 3: int} */
    private static function redisConfig(): array
    {
        $host = getenv('SAND_TEST_REDIS_HOST');
        $port = getenv('SAND_TEST_REDIS_PORT');
        $password = getenv('SAND_TEST_REDIS_PASSWORD');
        $database = getenv('SAND_TEST_REDIS_DB');

        return [
            is_string($host) && $host !== '' ? $host : '127.0.0.1',
            is_string($port) && ctype_digit($port) ? (int) $port : 6379,
            is_string($password) ? $password : '',
            is_string($database) && ctype_digit($database) ? (int) $database : 0,
        ];
    }
}
