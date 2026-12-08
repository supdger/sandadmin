<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ConnectionDefinition;
use Sandadmin\Infra\Db\DatabaseUse;
use Sandadmin\Infra\Db\ReplicaHeartbeat;
use Sandadmin\Infra\Db\ReplicaReader;
use Sandadmin\Infra\Db\ReplicaSample;
use Sandadmin\Infra\Db\ReplicaSelector;
use Sandadmin\Infra\Db\RoutedDatabase;
use Sandadmin\Infra\Db\SelectQuery;
use Sandadmin\Infra\Health\DatabaseMetrics;

final class RoutedDatabaseTest extends TestCase
{
    public function testPinsTransactionsAndAuthz(): void
    {
        [$primary, $replica] = [self::sqlite(), self::sqlite()];
        $primary->executeStatement('CREATE TABLE items (id integer primary key, name varchar(20))');
        $replica->executeStatement('CREATE TABLE items (id integer primary key, name varchar(20))');
        $primary->insert('items', ['id' => 1, 'name' => 'primary']);
        $replica->insert('items', ['id' => 1, 'name' => 'replica']);
        $routed = self::routed($primary, $replica);
        $use = DatabaseUse::begin(str_repeat('a', 32));
        $use->bindSubject(\Sandadmin\Infra\Db\VerifiedDatabaseSubject::forUser(7));

        $value = $routed->transactional($use, fn (Connection $connection) => $connection->fetchOne('SELECT name FROM items WHERE id = 1'));
        self::assertSame('primary', $value);
        self::assertTrue($use->pinned());
        self::assertSame($primary, $routed->forAuthz($use));
    }

    public function testRetriesOnlyBufferedSelectOnce(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))
            ->method('fetchAllAssociative')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new \PDOException('server closed the connection')),
                [['id' => 1]],
            );
        $routed = self::routed($connection, null);
        $use = DatabaseUse::begin(null);

        $rows = $routed->consistent($use, fn (ReplicaReader $reader): array => $reader->fetchAll(new SelectQuery('SELECT id FROM items')));

        self::assertSame([['id' => 1]], $rows);
    }

    public function testNeverReplaysUnknownWrite(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->willThrowException(new \PDOException('server closed the connection'));
        $routed = self::routed($connection, null);
        $use = DatabaseUse::begin(null);

        try {
            $routed->write($use, fn (Connection $db): int => (int) $db->executeStatement('UPDATE items SET id = 2'));
            self::fail('写入结果不明未抛出');
        } catch (\Sandadmin\Infra\Db\DatabaseFailure $error) {
            self::assertSame('WRITE_OUTCOME_UNKNOWN', $error->category);
        }
    }

    public function testUseCloseRollsBackTransactionResidue(): void
    {
        $primary = self::sqlite();
        $primary->executeStatement('CREATE TABLE items (id integer primary key)');
        $routed = self::routed($primary, null);
        $use = DatabaseUse::begin(null);

        $routed->write($use, static function (Connection $connection): bool {
            $connection->beginTransaction();

            return true;
        });
        self::assertTrue($primary->isTransactionActive());
        try {
            $use->close();
            self::fail('残留事务未按清理失败抛出');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('清理失败', $error->getMessage());
        }
        self::assertFalse($primary->isTransactionActive());
    }

    private static function routed(Connection $primary, ?Connection $replica): RoutedDatabase
    {
        $definition = new ConnectionDefinition(
            'host', 'host', 'pdo_pgsql', 'host',
            ['driver' => 'pdo_pgsql', 'host' => 'primary', 'port' => 5432, 'dbname' => 'app', 'user' => 'u', 'password' => 'p', 'charset' => 'utf8', 'options' => []],
            $replica === null ? null : ['driver' => 'pdo_pgsql', 'host' => 'replica', 'port' => 5432, 'dbname' => 'app', 'user' => 'u', 'password' => 'p', 'charset' => 'utf8', 'options' => []],
            'host', 4, $replica === null ? null : str_repeat('a', 32), 10, 15, 'sand_system_',
        );

        return new RoutedDatabase($definition, static fn () => $primary, $replica === null ? null : static fn () => $replica, null, new ReplicaHeartbeat(), new ReplicaSelector(), new DatabaseMetrics());
    }

    private static function sqlite(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }
}
