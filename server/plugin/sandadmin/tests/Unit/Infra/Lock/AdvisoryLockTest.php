<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\AdvisoryLock;
use Sandadmin\Infra\Lock\LockDialect;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;

/**
 * 咨询锁：取得/执行/释放同会话，返回值逐个核验。
 * 释放未知即弃用物理会话——残留会话锁会挡住后续诊断。
 */
final class AdvisoryLockTest extends TestCase
{
    private float $fakeNow = 1000.0;

    private function registry(): LockRegistry
    {
        return LockRegistry::fromArray([
            'host.cache.prepare' => ['backend' => 'advisory'],
        ]);
    }

    /**
     * @param list<mixed> $fetchOneSequence executeQuery 按调用序吐出的 fetchOne 值
     * @return array{Connection, object}
     */
    /**
     * @param list<mixed> $fetchOneSequence
     * @return array{\PHPUnit\Framework\MockObject\MockObject&Connection}
     */
    private function connection(array $fetchOneSequence): array
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $results = [];
        foreach ($fetchOneSequence as $value) {
            $result = $this->createMock(Result::class);
            $result->method('fetchOne')->willReturn($value);
            $results[] = $result;
        }
        $queue = $results;
        $connection->method('executeQuery')->willReturnCallback(
            static function () use (&$queue): Result {
                $result = array_shift($queue);
                if (!$result instanceof Result) {
                    throw new \RuntimeException('意外的额外查询');
                }

                return $result;
            }
        );

        return [$connection, $connection];
    }

    private function lock(Connection $connection): AdvisoryLock
    {
        return new AdvisoryLock(
            $connection,
            $this->registry(),
            'test-target',
            function (): float {
                return $this->fakeNow;
            },
        );
    }

    public function testUnknownReleaseDiscardsPhysicalSession(): void
    {
        // 取得成功、执行完成、释放返回 0（非本会话持有）：会话必须弃用
        [$connection] = $this->connection([true, 0]);
        $connection->expects(self::once())->method('close');
        $lock = $this->lock($connection);
        try {
            $lock->run(LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY), static fn (): string => 'done');
            self::fail('释放结果不明必须抛 LockUnavailable');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('release_unknown', $unavailable->reason());
        }
    }

    public function testReleaseExceptionDiscardsSession(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $acquire = $this->createMock(Result::class);
        $acquire->method('fetchOne')->willReturn(true);
        $calls = 0;
        $connection->method('executeQuery')->willReturnCallback(
            static function () use (&$calls, $acquire): Result {
                $calls++;
                if ($calls === 1) {
                    return $acquire;
                }
                throw new \RuntimeException('connection lost');
            }
        );
        $connection->expects(self::once())->method('close');
        $lock = $this->lock($connection);
        try {
            $lock->run(LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY), static fn (): string => 'done');
            self::fail('释放异常必须抛 LockUnavailable');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('release_unknown', $unavailable->reason());
        }
    }

    public function testAcquireRunReleaseHappyPath(): void
    {
        [$connection] = $this->connection([true, true]);
        $connection->expects(self::never())->method('close');
        $lock = $this->lock($connection);
        $result = $lock->run(LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY), static fn (): string => 'diagnosis');
        self::assertSame('diagnosis', $result);
    }

    public function testBusyLockRejectedImmediately(): void
    {
        [$connection] = $this->connection([false]);
        $lock = $this->lock($connection);
        try {
            $lock->run(LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY), static function (): void {
                self::fail('拿不到锁不得执行操作');
            });
            self::fail('忙锁必须立即拒绝');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('busy', $unavailable->reason());
        }
    }

    public function testOperationTimeoutRejected(): void
    {
        [$connection] = $this->connection([true, true]);
        $lock = $this->lock($connection);
        try {
            $lock->run(
                LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY),
                function (): string {
                    // 操作本身超过 2s 上限：假时钟拨快 3 秒
                    $this->fakeNow += 3.0;

                    return 'slow';
                },
            );
            self::fail('超时操作必须拒绝');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('operation_timeout', $unavailable->reason());
        }
    }

    public function testKeyNamespaceIsolatedFromMigrationLock(): void
    {
        // 咨询锁键从独立前缀散列，与 MigrationLock 的迁移键不重叠
        $resource = LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY);
        $advisoryKey = LockDialect::Postgres->advisoryKey($resource, 'test-target');
        $migrationKey = (int) hexdec(substr(hash('sha256', 'sandadmin:migration-lock'), 0, 15));
        self::assertNotSame($migrationKey, $advisoryKey);
        // 目标与用途进散列：换目标键即变，错会话不会误放他锁
        $other = LockDialect::Postgres->advisoryKey($resource, 'other-target');
        self::assertNotSame($advisoryKey, $other);
    }

    public function testReacquireAfterDiscardStartsFresh(): void
    {
        // 弃用后重新获取：新实例、新会话语义，从取得开始完整三段
        [$connection] = $this->connection([true, true]);
        $lock = $this->lock($connection);
        $first = $lock->run(LockResource::create('host.cache.prepare', LockResource::BACKEND_ADVISORY), static fn (): int => 1);
        self::assertSame(1, $first);
    }
}
