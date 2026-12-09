<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Health;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Health\ReadinessChecker;

/** 就绪聚合纯逻辑：Redis disabled 不否决；database 失败时迁移不再假查。 */
final class ReadinessCheckerTest extends TestCase
{
    public function testReadyWhenRedisDisabledAndOtherChecksPass(): void
    {
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            null,
        );
        $report = $checker->check();

        self::assertTrue($report->ready());
        self::assertNull($report->redis);
        self::assertSame('disabled', $report->checks()['redis']['status']);
        self::assertSame('0007', $report->currentMigration);
    }

    public function testRedisFailureRejectsReadinessWhenEnabled(): void
    {
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            static fn (): bool => false,
        );
        $report = $checker->check();

        self::assertFalse($report->ready());
        self::assertSame('fail', $report->checks()['redis']['status']);
    }

    public function testMigrationPendingRejectsReadiness(): void
    {
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => false, 'applied' => 6, 'pending' => 1, 'current' => '0006', 'expected' => '0007'],
            null,
        );
        $report = $checker->check();

        self::assertFalse($report->ready());
        self::assertFalse($report->migrations);
        self::assertSame(1, $report->pendingMigrations);
    }

    public function testDatabaseFailureSkipsMigrationProbe(): void
    {
        $migrationCalled = false;
        $checker = new ReadinessChecker(
            static fn (): bool => false,
            static function () use (&$migrationCalled): array {
                $migrationCalled = true;

                return ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'];
            },
            null,
        );
        $report = $checker->check();

        self::assertFalse($report->ready());
        self::assertFalse($migrationCalled);
        self::assertFalse($report->migrations);
    }


    public function testRequiredRedisRoleStillGatesReady(): void
    {
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            static fn (): bool => false,
            static fn (): string => 'ok',
        );
        $report = $checker->check();

        self::assertFalse($report->ready());
        self::assertSame('fail', $report->checks()['redis']['status']);
        self::assertSame('ok', $report->checks()['database_replica']['status']);
    }

    public function testReplicaDegradedDoesNotRejectReadiness(): void
    {
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            null,
            static fn (): string => 'degraded',
        );
        $report = $checker->check();

        self::assertTrue($report->ready());
        self::assertSame('degraded', $report->checks()['database_replica']['status']);
    }

    public function testRedisEnabledFollowsRealFeatureConfiguration(): void
    {
        self::assertFalse(ReadinessChecker::redisEnabled('file', 'file', 'file', 'db'));
        self::assertTrue(ReadinessChecker::redisEnabled('redis', 'file', 'file', 'db'));
        self::assertTrue(ReadinessChecker::redisEnabled('file', 'redis', 'file', 'db'));
        self::assertTrue(ReadinessChecker::redisEnabled('file', 'file', 'redis', 'db'));
        self::assertTrue(ReadinessChecker::redisEnabled('file', 'file', 'redis_cluster', 'db'));
        self::assertTrue(ReadinessChecker::redisEnabled('file', 'file', 'file', 'redis'));
    }
}
