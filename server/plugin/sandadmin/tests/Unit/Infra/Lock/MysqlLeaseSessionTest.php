<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockUnavailable;

/** 只有业务库权限的 MySQL 账号也能证明物理会话没有换过。 */
final class MysqlLeaseSessionTest extends TestCase
{
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ?string $mark = null;

    private int $marks = 0;

    /** @var array<string, mixed> */
    private array $lockRow = ['id' => 1, 'owner_id' => null, 'lease_token' => null, 'expire_time' => null, 'fence_token' => 0];

    /** 服务器重启后连接号可能从头复用，所以换会话时只清掉会话内标记。 */
    public function testReplacedSessionRejectsLeaseEvenWithSameConnectionId(): void
    {
        $connection = $this->connection();
        $registry = LockRegistry::fromArray(['host.plugin.lifecycle' => ['backend' => 'database']]);
        $lock = new DatabaseLeaseLock($connection, $registry, self::OWNER, static fn (): float => 1000.0);

        $lease = $lock->acquire($registry->resource('host.plugin.lifecycle'));
        self::assertInstanceOf(DatabaseLease::class, $lease);
        $lock->guard($lease, $connection);
        $lock->guard($lease, $connection);
        self::assertSame(1, $this->marks, '同一会话只建一次标记');

        $this->mark = null;
        try {
            $lock->guard($lease, $connection);
            self::fail('会话更换后旧租约不得继续写入');
        } catch (LockUnavailable $error) {
            self::assertSame('session_mismatch', $error->reason());
        }
    }

    private function connection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQL84Platform());
        // 授予前没有外层事务，授予后的核验都在活跃事务内
        $connection->method('isTransactionActive')->willReturnCallback(fn (): bool => $this->lockRow['owner_id'] !== null);
        $connection->method('executeQuery')->willReturnCallback(fn (string $sql): Result => $this->query($sql));
        $connection->method('fetchOne')->willReturnCallback(fn (string $sql): mixed => $this->query($sql)->fetchOne());
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            if (str_contains($sql, 'UUID()')) {
                $this->marks++;
                $this->mark = 'mark-' . $this->marks;
            } elseif (str_starts_with($sql, 'UPDATE sand_system_lock')) {
                $this->lockRow = array_intersect_key($params, $this->lockRow) + $this->lockRow;
            }

            return 1;
        });

        return $connection;
    }

    private function query(string $sql): Result
    {
        self::assertStringNotContainsString('performance_schema', $sql, '最小权限账号读不了这个库');
        $result = $this->createMock(Result::class);
        if (str_contains($sql, '@@server_uuid')) {
            $result->method('fetchAssociative')->willReturn([
                'server_uuid' => 'c0a80101-0000-0000-0000-000000000001',
                'connection_id' => 42,
                'read_only' => 0,
                'super_read_only' => 0,
            ]);
        } elseif (str_contains($sql, '@sandadmin_lock_session_generation')) {
            $result->method('fetchOne')->willReturn($this->mark);
        } elseif (str_contains($sql, 'FOR UPDATE')) {
            $result->method('fetchAssociative')->willReturn($this->lockRow);
        } else {
            $result->method('fetchOne')->willReturn('2027-01-01 00:00:00.000');
        }

        return $result;
    }
}
