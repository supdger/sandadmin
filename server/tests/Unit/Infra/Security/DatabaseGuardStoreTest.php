<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Security;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardPolicy;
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

    public function testPostgresqlFailureUsesAtomicIncrementUpsert(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn(new \Doctrine\DBAL\Driver\PDO\PgSQL\Driver());
        $connection->method('getParams')->willReturn(['serverVersion' => '15.0']);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with(
                self::callback(static function (mixed $sql): bool {
                    return is_string($sql)
                        && str_contains($sql, 'ON CONFLICT (subject_kind, subject_hash)')
                        && str_contains($sql, 't.failed_count + 1')
                        && str_contains($sql, 'POWER(2,')
                        && !str_contains($sql, 'GREATEST(1,')
                        && !str_contains($sql, 'LEAST(t.first_failed_time');
                }),
                self::identicalTo(['kind' => 'ip', 'hash' => str_repeat('b', 64)]),
            )
            ->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(false);
        $store = new DatabaseGuardStore($connection, 10);

        $store->recordFailure('ip', str_repeat('b', 64), new GuardPolicy(3, 5, 10, 40, 100, 60), false, 120, 180);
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

    public function testMysqlFailureKeepsAtomicIncrementAssignmentOrder(): void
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
                    $lock = strpos($sql, 'locked_until_time = CASE');
                    $first = strpos($sql, 'first_failed_time = IF(');
                    $last = strpos($sql, 'last_failed_time = FROM_UNIXTIME');
                    $count = strpos($sql, 'failed_count = IF(');

                    return $lock !== false
                        && $first !== false
                        && $last !== false
                        && $count !== false
                        && $count < $first
                        && $first < $lock
                        && $lock < $last
                        && str_contains($sql, 'failed_count + 1')
                        && !str_contains($sql, 'GREATEST(1,');
                }),
                self::identicalTo(['kind' => 'device', 'hash' => str_repeat('c', 64)]),
            )
            ->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(false);
        $store = new DatabaseGuardStore($connection, 10);

        $store->recordFailure('pair', str_repeat('c', 64), new GuardPolicy(3, 5, 10, 40, 100, 60), true, 120, 180);
    }
}
