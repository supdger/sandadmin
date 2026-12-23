<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;

final class DatabaseUrlParserTest extends TestCase
{
    /**
     * @return iterable<string, array{scheme: string, driver: string}>
     */
    public static function schemeCases(): iterable
    {
        yield 'mysql' => ['scheme' => 'mysql', 'driver' => 'pdo_mysql'];
        yield 'mysqli' => ['scheme' => 'mysqli', 'driver' => 'pdo_mysql'];
        yield 'pdo-mysql' => ['scheme' => 'pdo-mysql', 'driver' => 'pdo_mysql'];
        yield 'pgsql' => ['scheme' => 'pgsql', 'driver' => 'pdo_pgsql'];
        yield 'postgres' => ['scheme' => 'postgres', 'driver' => 'pdo_pgsql'];
        yield 'postgresql' => ['scheme' => 'postgresql', 'driver' => 'pdo_pgsql'];
        yield 'pdo-pgsql' => ['scheme' => 'pdo-pgsql', 'driver' => 'pdo_pgsql'];
    }

    #[DataProvider('schemeCases')]
    public function testSchemeMapping(string $scheme, string $driver): void
    {
        $params = DatabaseUrlParser::parse($scheme . '://user:pass@db.example:5432/app');

        self::assertSame($driver, $params['driver'] ?? null);
    }

    public function testParsesConnectionParts(): void
    {
        $params = DatabaseUrlParser::parse('mysql://user:pass@db.example:3307/app?charset=utf8mb4');

        self::assertSame('pdo_mysql', $params['driver'] ?? null);
        self::assertSame('db.example', $params['host'] ?? null);
        self::assertSame(3307, $params['port'] ?? null);
        self::assertSame('user', $params['user'] ?? null);
        self::assertSame('pass', $params['password'] ?? null);
        self::assertSame('app', $params['dbname'] ?? null);
        self::assertSame('utf8mb4', $params['charset'] ?? null);
    }

    public function testEncodedQueryValuesDecodeExactlyOnce(): void
    {
        $params = DatabaseUrlParser::parse('pgsql://user:pass@db.example/app?sslrootcert=%2Ftmp%2Fca%2Bprod.pem&charset=utf8mb4');

        self::assertSame('/tmp/ca+prod.pem', $params['sslrootcert'] ?? null);
        self::assertSame('utf8mb4', $params['charset'] ?? null);
    }

    public function testUppercaseSchemeAccepted(): void
    {
        $params = DatabaseUrlParser::parse('POSTGRESQL://user:pass@db.example/app');

        self::assertSame('pdo_pgsql', $params['driver'] ?? null);
    }

    /**
     * @return iterable<string, array{url: string}>
     */
    public static function invalidUrlCases(): iterable
    {
        yield 'sqlite 不在服务端支持面' => ['url' => 'sqlite:///tmp/app.db'];
        yield 'oracle 未知 scheme' => ['url' => 'oracle://user:pass@db.example/app'];
        yield '缺少 scheme' => ['url' => 'user:pass@db.example/app'];
        yield '空 scheme' => ['url' => '://user:pass@db.example/app'];
    }

    #[DataProvider('invalidUrlCases')]
    public function testInvalidSchemeRejected(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatabaseUrlParser::parse($url);
    }
}
