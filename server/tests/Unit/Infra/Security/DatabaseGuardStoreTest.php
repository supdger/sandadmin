<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Infra\Security\DatabaseGuardStore;

final class DatabaseGuardStoreTest extends TestCase
{
    public function testPostgresqlLoadMapsPairAndLockedState(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new \Doctrine\DBAL\Driver\PDO\PgSQL\Driver());
        $connection->method('getParams')->willReturn(['serverVersion' => '15.0']);
        $connection->expects(self::once())
            ->method('fetchAssociative')
            ->with(
                self::stringContains('EXTRACT(EPOCH FROM first_failed_time)'),
                self::identicalTo(['kind' => 'device', 'hash' => str_repeat('a', 64)]),
            )
            ->willReturn([
                'failures' => 10,
                'first_failure' => 100,
                'last_failure' => 120,
                'blocked_until' => 130,
            ]);
        $store = new DatabaseGuardStore($connection, 10);

        $state = $store->load('pair', str_repeat('a', 64));

        self::assertSame(10, $state->failures);
        self::assertSame(100, $state->firstFailure);
        self::assertSame(120, $state->lastFailure);
        self::assertSame(130, $state->blockedUntil);
        self::assertSame(GuardPhase::Locked, $state->phase);
    }

    public function testPostgresqlSaveUsesAtomicMonotonicUpsert(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new \Doctrine\DBAL\Driver\PDO\PgSQL\Driver());
        $connection->method('getParams')->willReturn(['serverVersion' => '15.0']);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::logicalAnd(
                    self::stringContains('ON CONFLICT (subject_kind, subject_hash)'),
                    self::stringContains('GREATEST(1,'),
                    self::stringContains('LEAST(t.first_failed_time'),
                ),
                self::identicalTo(['kind' => 'ip', 'hash' => str_repeat('b', 64)]),
            )
            ->willReturn(1);
        $store = new DatabaseGuardStore($connection, 10);

        $store->save('ip', str_repeat('b', 64), new GuardSubject(3, 100, 120, 130, GuardPhase::Cooling), time() + 60);
    }

    public function testPruneUsesConfiguredRetention(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new \Doctrine\DBAL\Driver\PDO\MySQL\Driver());
        $connection->method('getParams')->willReturn(['serverVersion' => '8.4.0']);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(self::stringContains('INTERVAL 172800 SECOND'))
            ->willReturn(2);
        $store = new DatabaseGuardStore($connection, 10, 172800);

        self::assertSame(2, $store->prune());
    }

    public function testMysqlSaveKeepsLockMergeAtomicAndOrdered(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new \Doctrine\DBAL\Driver\PDO\MySQL\Driver());
        $connection->method('getParams')->willReturn(['serverVersion' => '8.4.0']);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::callback(static function (mixed $sql): bool {
                    if (!is_string($sql) || !str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
                        return false;
                    }
                    $lock = strpos($sql, 'locked_until_time = IF(');
                    $last = strpos($sql, 'last_failed_time = GREATEST');

                    return $lock !== false && $last !== false && $lock < $last;
                }),
                self::anything(),
            )
            ->willReturn(1);
        $store = new DatabaseGuardStore($connection, 10);

        $store->save('pair', str_repeat('c', 64), new GuardSubject(10, 100, 120, 130, GuardPhase::Locked), time() + 60);
    }
}
