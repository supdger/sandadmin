<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception\NoIdentityValue;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\SqlDialect;

final class SqlDialectInsertTest extends TestCase
{
    public function testDbalPostgresqlAppendsReturning(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 7, 'name' => 'alice']);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                'INSERT INTO sand_system_user (name) VALUES (:name) RETURNING "id", "name"',
                ['name' => 'alice'],
            )
            ->willReturn($result);

        $row = $this->createPostgresql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name)',
            ['name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );

        self::assertSame(['id' => 7, 'name' => 'alice'], $row);
    }

    public function testDbalMysqlReturnsValuesAlreadyInParams(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with('INSERT INTO sand_system_user (id, name) VALUES (:id, :name)', ['id' => 9, 'name' => 'alice'])
            ->willReturn(1);
        $connection->expects($this->never())->method('executeQuery');
        $connection->expects($this->never())->method('lastInsertId');

        $row = $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (id, name) VALUES (:id, :name)',
            ['id' => 9, 'name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );

        self::assertSame(['id' => 9, 'name' => 'alice'], $row);
    }

    public function testDbalMysqlReadsBackByLastInsertId(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 42, 'name' => 'alice']);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with('INSERT INTO sand_system_user (name) VALUES (:name)', ['name' => 'alice'])
            ->willReturn(1);
        $connection->expects($this->once())->method('lastInsertId')->willReturn(42);
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                'SELECT `id`, `name` FROM `sand_system_user` WHERE `id` = :__sand_key',
                ['__sand_key' => 42],
            )
            ->willReturn($result);

        $row = $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name)',
            ['name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );

        self::assertSame(['id' => 42, 'name' => 'alice'], $row);
    }

    public function testDbalMysqlReadsBackByExplicitKeyWithoutAutoIncrement(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['id' => 'snowflake-1', 'name' => 'alice', 'create_time' => '2026-01-01 00:00:00']);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(1);
        $connection->expects($this->never())->method('lastInsertId');
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                'SELECT `id`, `name`, `create_time` FROM `sand_system_user` WHERE `id` = :__sand_key',
                ['__sand_key' => 'snowflake-1'],
            )
            ->willReturn($result);

        $row = $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (id, name) VALUES (:id, :name)',
            ['id' => 'snowflake-1', 'name' => 'alice'],
            'sand_system_user',
            ['id', 'name', 'create_time'],
        );

        self::assertSame('snowflake-1', $row['id'] ?? null);
    }

    public function testDbalMysqlRejectsMissingKeyInsteadOfGuessing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('lastInsertId')->willReturn('0');
        $connection->expects($this->never())->method('executeQuery');

        $this->expectException(\RuntimeException::class);

        $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name)',
            ['name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );
    }

    public function testDbalMysqlWrapsMissingIdentityValue(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('lastInsertId')->willThrowException(new DriverException(NoIdentityValue::new(), null));
        $connection->expects($this->never())->method('executeQuery');

        $this->expectException(\RuntimeException::class);

        $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name)',
            ['name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );
    }

    public function testInsertSqlWithReturningRejectedBeforeExecution(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeQuery');
        $connection->expects($this->never())->method('executeStatement');

        $this->expectException(\InvalidArgumentException::class);

        $this->createPostgresql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name) RETURNING id',
            ['name' => 'alice'],
            'sand_system_user',
            ['id'],
        );
    }

    public function testInsertSqlRejectsUnsafeTableAndColumns(): void
    {
        $connection = $this->createMock(Connection::class);

        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name)',
            ['name' => 'alice'],
            'sand_system_user;DROP',
            ['id'],
        );
    }

    public function testInsertSqlRejectsMultipleStatements(): void
    {
        $connection = $this->createMock(Connection::class);

        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->insertAndReturn(
            $connection,
            'INSERT INTO sand_system_user (name) VALUES (:name); DELETE FROM sand_system_user',
            ['name' => 'alice'],
            'sand_system_user',
            ['id'],
        );
    }

    public function testPdoPostgresqlAppendsReturning(): void
    {
        $pdo = new FakePdo('pgsql', '15.3');
        $pdo->rows[] = ['id' => 8, 'name' => 'alice'];
        $dialect = SqlDialect::fromPdo($pdo);

        $row = $dialect->pdoInsertAndReturn(
            $pdo,
            'INSERT INTO sand_system_user (name) VALUES (:name);',
            ['name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );

        self::assertSame(['id' => 8, 'name' => 'alice'], $row);
        self::assertSame(
            ['INSERT INTO sand_system_user (name) VALUES (:name) RETURNING "id", "name"'],
            $pdo->queries,
        );
        self::assertSame(['name' => 'alice'], $pdo->statements[0]->params);
    }

    public function testPdoMysqlReadsBackByLastInsertId(): void
    {
        $pdo = new FakePdo('mysql', '8.4.0');
        $pdo->insertId = '43';
        $pdo->rows = [false, ['id' => 43, 'name' => 'alice']];
        $dialect = SqlDialect::fromPdo($pdo);

        $row = $dialect->pdoInsertAndReturn(
            $pdo,
            'INSERT INTO sand_system_user (name) VALUES (:name)',
            ['name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );

        self::assertSame(['id' => 43, 'name' => 'alice'], $row);
        self::assertSame(
            [
                'INSERT INTO sand_system_user (name) VALUES (:name)',
                'SELECT `id`, `name` FROM `sand_system_user` WHERE `id` = :__sand_key',
            ],
            $pdo->queries,
        );
        self::assertSame(['__sand_key' => '43'], $pdo->statements[1]->params);
    }

    public function testPdoMysqlReturnsValuesAlreadyInParams(): void
    {
        $pdo = new FakePdo('mysql', '8.4.0');
        $dialect = SqlDialect::fromPdo($pdo);

        $row = $dialect->pdoInsertAndReturn(
            $pdo,
            'INSERT INTO sand_system_user (id, name) VALUES (:id, :name)',
            [':id' => 10, ':name' => 'alice'],
            'sand_system_user',
            ['id', 'name'],
        );

        self::assertSame(['id' => 10, 'name' => 'alice'], $row);
        self::assertCount(1, $pdo->queries);
    }

    private function createMysql(): SqlDialect
    {
        return SqlDialect::fromConnection(DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'serverVersion' => '8.4.0',
        ]));
    }

    private function createPostgresql(): SqlDialect
    {
        return SqlDialect::fromConnection(DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'serverVersion' => '15.0',
        ]));
    }
}
