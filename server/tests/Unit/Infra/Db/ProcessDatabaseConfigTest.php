<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ProcessDatabase;

final class ProcessDatabaseConfigTest extends TestCase
{
    private static string $caFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$caFile = sys_get_temp_dir() . '/sand-process-db-config-ca-' . getmypid() . '.pem';
        file_put_contents(self::$caFile, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$caFile !== '' && is_file(self::$caFile)) {
            @unlink(self::$caFile);
        }
    }

    public function testMysqlDriverSelectedWithoutConnecting(): void
    {
        $connection = (new ProcessDatabase([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
            'tls' => ['mode' => 'verify-full', 'ca' => self::$caFile],
        ]))->dbal();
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
        $connection = (new ProcessDatabase([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
            'charset' => 'utf8',
            'tls' => ['mode' => 'verify-full', 'ca' => self::$caFile],
        ]))->dbal();

        self::assertSame('utf8', $connection->getParams()['charset'] ?? null);
    }

    public function testTypeMysqlSelected(): void
    {
        $connection = (new ProcessDatabase([
            'type' => 'mysqli',
            'hostname' => 'db.example',
            'hostport' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
            'tls' => ['mode' => 'verify-full', 'ca' => self::$caFile],
        ]))->dbal();

        self::assertSame('pdo_mysql', $connection->getParams()['driver'] ?? null);
    }

    public function testUrlSelectedWithoutConnecting(): void
    {
        $connection = (new ProcessDatabase([
            'url' => 'pdo-mysql://appuser:pass@db.example/app?charset=utf8mb4',
            'tls' => ['mode' => 'verify-full', 'ca' => self::$caFile],
        ]))->dbal();
        $params = $connection->getParams();

        self::assertSame('pdo_mysql', $params['driver'] ?? null);
        self::assertSame(3306, $params['port'] ?? null);
        self::assertSame('db.example', $params['host'] ?? null);
        self::assertSame('app', $params['dbname'] ?? null);
    }

    public function testPgsqlBehaviorKept(): void
    {
        $connection = (new ProcessDatabase([
            'driver' => 'pgsql',
            'host' => 'db.example',
            'port' => 5433,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
            'tls' => ['mode' => 'verify-full', 'ca' => self::$caFile],
        ]))->dbal();
        $params = $connection->getParams();

        self::assertSame('pdo_pgsql', $params['driver'] ?? null);
        self::assertSame('utf8', $params['charset'] ?? null);
    }

    public function testIncompleteConfigRejected(): void
    {
        $this->expectException(\RuntimeException::class);

        (new ProcessDatabase([
            'driver' => 'mysql',
            'host' => 'db.example',
            'database' => 'app',
        ]))->dbal();
    }
}
