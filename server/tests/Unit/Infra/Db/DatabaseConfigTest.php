<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseConfig;

final class DatabaseConfigTest extends TestCase
{
    public function testMysqlConfigUsesUtf8mb4(): void
    {
        $config = DatabaseConfig::normalize([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]);

        self::assertSame('pdo_mysql', $config['driver']);
        self::assertSame('utf8mb4', $config['charset']);
        self::assertSame(
            'mysql:host=db.example;port=3307;dbname=app;charset=utf8mb4',
            DatabaseConfig::buildPdoDsn($config),
        );
    }

    public function testExplicitMysqlCharsetIsKept(): void
    {
        $config = DatabaseConfig::normalize([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3307,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
            'charset' => 'utf8',
        ]);

        self::assertSame('utf8', $config['charset']);
        self::assertSame(
            'mysql:host=db.example;port=3307;dbname=app;charset=utf8',
            DatabaseConfig::buildPdoDsn($config),
        );
    }

    public function testTypeAndThinkOrmAliasesAreRead(): void
    {
        $config = DatabaseConfig::normalize([
            'type' => 'mysqli',
            'hostname' => 'db.example',
            'hostport' => '3308',
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]);

        self::assertSame('pdo_mysql', $config['driver']);
        self::assertSame(3308, $config['port']);
    }

    public function testUrlSuppliesConnectionParams(): void
    {
        $config = DatabaseConfig::normalize([
            'url' => 'postgresql://appuser:pass@db.example:5433/app?sslmode=verify-full',
        ]);

        self::assertSame('pdo_pgsql', $config['driver']);
        self::assertSame('db.example', $config['host']);
        self::assertSame(5433, $config['port']);
        self::assertSame('app', $config['dbname']);
        self::assertSame('appuser', $config['user']);
        self::assertSame('verify-full', $config['options']['sslmode']);
        self::assertSame(
            'pgsql:host=db.example;port=5433;dbname=app',
            DatabaseConfig::buildPdoDsn($config),
        );
    }

    /**
     * 集成测试基座按 SAND_TEST_DB_URL 建 PDO 连接时走同一条 normalize+buildPdoDsn 路径。
     *
     * @return iterable<string, array{url: string, dsn: string}>
     */
    public static function mysqlUrlCases(): iterable
    {
        yield 'mysql scheme' => [
            'url' => 'mysql://appuser:pass@db.example:3307/app',
            'dsn' => 'mysql:host=db.example;port=3307;dbname=app;charset=utf8mb4',
        ];
        yield 'pdo-mysql scheme' => [
            'url' => 'pdo-mysql://appuser:pass@db.example:3307/app',
            'dsn' => 'mysql:host=db.example;port=3307;dbname=app;charset=utf8mb4',
        ];
    }

    #[DataProvider('mysqlUrlCases')]
    public function testMysqlUrlBuildsMysqlPdoDsn(string $url, string $dsn): void
    {
        $config = DatabaseConfig::normalize(['url' => $url]);

        self::assertSame('pdo_mysql', $config['driver']);
        self::assertSame($dsn, DatabaseConfig::buildPdoDsn($config));
    }

    public function testMissingPortUsesDriverDefault(): void
    {
        $config = DatabaseConfig::normalize([
            'driver' => 'pdo-mysql',
            'host' => 'db.example',
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]);

        self::assertSame(3306, $config['port']);
    }

    public function testExplicitConfigConflictingWithUrlIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatabaseConfig::normalize([
            'url' => 'mysql://urluser:urlpass@urlhost:3306/urldb',
            'host' => 'db.example',
            'port' => 3309,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]);
    }

    public function testExplicitConfigMatchingUrlIsAccepted(): void
    {
        $config = DatabaseConfig::normalize([
            'url' => 'mysql://appuser:pass@db.example:3309/app',
            'host' => 'db.example',
            'port' => 3309,
            'database' => 'app',
            'username' => 'appuser',
            'password' => 'pass',
        ]);

        self::assertSame('pdo_mysql', $config['driver']);
        self::assertSame('db.example', $config['host']);
        self::assertSame(3309, $config['port']);
        self::assertSame('app', $config['dbname']);
        self::assertSame('appuser', $config['user']);
        self::assertSame('pass', $config['password']);
    }

    public function testUnknownDriverRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatabaseConfig::normalize([
            'driver' => 'sqlite',
            'host' => 'db.example',
            'port' => 1,
            'database' => 'app',
            'username' => 'appuser',
        ]);
    }

    public function testIncompleteConfigRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatabaseConfig::normalize([
            'driver' => 'mysql',
            'host' => 'db.example',
            'port' => 3306,
            'database' => 'app',
        ]);
    }
}
