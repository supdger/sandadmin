<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockUnavailable;

/** 租约的提交边界：嵌在外层事务里只是保存点，外层回滚会让已返回的结果失效。 */
final class DatabaseLeaseLockTest extends TestCase
{
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @return iterable<string, array{string}> */
    public static function operations(): iterable
    {
        yield 'acquire' => ['acquire'];
        yield 'renew' => ['renew'];
        yield 'release' => ['release'];
    }

    #[DataProvider('operations')]
    public function testLeaseChangeInsideOuterTransactionRejected(string $operation): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::never())->method('beginTransaction');
        $connection->expects(self::never())->method('rollBack');
        $connection->expects(self::never())->method('close');
        $registry = LockRegistry::fromArray(['host.plugin.lifecycle' => ['backend' => 'database']]);
        $resource = $registry->resource('host.plugin.lifecycle');
        $lock = new DatabaseLeaseLock($connection, $registry, self::OWNER, static fn (): float => 1000.0);
        $lease = DatabaseLease::create($resource, self::OWNER, str_repeat('t', 32), 1, 30000, 1000.0, 'pgsql:test');

        try {
            match ($operation) {
                'acquire' => $lock->acquire($resource),
                'renew' => $lock->renew($lease),
                default => $lock->release($lease),
            };
            self::fail('外层事务内不得变更租约');
        } catch (LockUnavailable $error) {
            self::assertSame('transaction_nested', $error->reason());
        }
    }
}
