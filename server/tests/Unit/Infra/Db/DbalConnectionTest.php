<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DbalConnection;

final class DbalConnectionTest extends TestCase
{
    public function testMysqlDriverSelectedWithoutConnecting(): void
    {
        $connection = DbalConnection::connection(self::insecureConfig([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]));
        $params = $connection->getParams();

        self::assertSame('pdo_mysql', $params['driver'] ?? null);
        self::assertSame('db.example', $params['host'] ?? null);
        self::assertSame(3307, $params['port'] ?? null);
        self::assertSame('app', $params['dbname'] ?? null);
        self::assertSame('appuser', $params['user'] ?? null);
        self::assertSame('utf8mb4', $params['charset'] ?? null);
    }

    public function testMysqlCharsetNotOverwritten(): void
    {
        $connection = DbalConnection::connection(self::insecureConfig([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
            'charset' => 'utf8',
        ]));

        self::assertSame('utf8', $connection->getParams()['charset'] ?? null);
    }

    public function testTypeMysqlSelected(): void
    {
        $connection = DbalConnection::connection(self::insecureConfig([
            'type' => 'mysqli',
            'hostname' => 'db.example',
            'hostport' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]));

        self::assertSame('pdo_mysql', $connection->getParams()['driver'] ?? null);
    }

    public function testUrlSelectedWithoutConnecting(): void
    {
        $connection = DbalConnection::connection(self::insecureConfig([
            'url' => 'pdo-mysql://appuser:pass@db.example/app?charset=utf8mb4',
        ]));
        $params = $connection->getParams();

        self::assertSame('pdo_mysql', $params['driver'] ?? null);
        self::assertSame(3306, $params['port'] ?? null);
        self::assertSame('db.example', $params['host'] ?? null);
        self::assertSame('app', $params['dbname'] ?? null);
    }

    public function testPgsqlBehaviorKept(): void
    {
        $connection = DbalConnection::connection(self::insecureConfig([
            'driver' => 'pgsql',
            'host' => 'db.example',
            'port' => 5433,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]));
        $params = $connection->getParams();

        self::assertSame('pdo_pgsql', $params['driver'] ?? null);
        self::assertSame('utf8', $params['charset'] ?? null);
    }

    public function testIncompleteConfigRejected(): void
    {
        $this->expectException(\RuntimeException::class);

        DbalConnection::connection([
            'driver' => 'mysql',
            'host' => 'db.example',
            'database' => 'app',
        ]);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function insecureConfig(array $config): array
    {
        $config['app_env'] = 'dev';
        $config['tls'] = ['mode' => 'disable', 'ca' => '', 'cert' => '', 'key' => ''];
        $config['allow_insecure_transport'] = true;
        $config['insecure_transport_ref'] = 'unit-test-fixture';

        return $config;
    }
}
