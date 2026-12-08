<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Schedule;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Schedule\MappedScheduleDefinitionSource;
use Sandadmin\Schedule\MappedScheduleHandlerFactory;
use Sandadmin\Schedule\ScheduleConfig;
use Sandadmin\Schedule\ScheduleContext;
use Sandadmin\Schedule\ScheduleEngine;
use Sandadmin\Schedule\ScheduleHandler;
use Sandadmin\Schedule\ScheduleSpec;
use Sandadmin\Tests\Integration\Support\PgScheduleCase;
use Sandadmin\Tests\Support\ArrayScheduleLock;
use Sandadmin\Tests\Support\FixedClock;

/**
 * 调度存储与执行引擎的真实双库验证；测试库须已应用基线迁移。
 */
#[Group('integration')]
final class PdoScheduleStoreTest extends PgScheduleCase
{
    public function testCronScheduleExecutesAndWritesRunInSameTransaction(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.tick', self::time($now));
        $store = self::scheduleStore(new MappedScheduleDefinitionSource([
            'host.tick' => ScheduleSpec::cron('* * * * *'),
        ]));
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $clock = new FixedClock('2026-01-01 00:00:00');
        $engine = new ScheduleEngine(
            $store,
            new MappedScheduleHandlerFactory(['host.tick' => $handler]),
            new ArrayScheduleLock(),
            $clock,
            new ScheduleConfig(),
            'integration-worker',
        );

        self::assertSame(1, $engine->tick());
        self::assertSame(1, $handler->count);

        $run = self::query('SELECT succeeded, error_code FROM sand_system_schedule_run')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($run);
        self::assertTrue(in_array($run['succeeded'], [true, 1, '1', 't'], true));
        self::assertNull($run['error_code']);
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.tick'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-01 00:01', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));
    }

    public function testAbortClaimRollsBackWithoutLosingNextRun(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.abort', self::time($now));
        $store = self::scheduleStore(new MappedScheduleDefinitionSource([
            'host.abort' => ScheduleSpec::cron('* * * * *'),
        ]));

        $claim = $store->beginClaim('host.abort', $now);
        self::assertNotNull($claim);
        $runId = $store->startRun($claim, 'schedule', $now);
        self::assertGreaterThan(0, $runId);
        $store->abortClaim($claim);

        $count = self::query('SELECT COUNT(*) FROM sand_system_schedule_run')->fetchColumn();
        self::assertSame(0, (int) $count);
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.abort'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-01 00:00', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));
    }

    public function testCronOverrideInScheduleJsonIsUsed(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.override', self::time($now), '{"freq":"cron","cron":"5 * * * *","misfire":"fire_once"}');
        $store = self::scheduleStore(new MappedScheduleDefinitionSource([]));
        $handler = new class implements ScheduleHandler {
            public function handle(ScheduleContext $context): void
            {
            }
        };
        $engine = new ScheduleEngine(
            $store,
            new MappedScheduleHandlerFactory(['host.override' => $handler]),
            new ArrayScheduleLock(),
            new FixedClock('2026-01-01 00:00:00'),
            new ScheduleConfig(),
            'integration-worker',
        );

        self::assertSame(1, $engine->tick());
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.override'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-01 00:05', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));
    }

    private static function query(string $sql): \PDOStatement
    {
        $statement = self::pdo()->query($sql);
        if (!$statement instanceof \PDOStatement) {
            self::fail('测试查询失败');
        }

        return $statement;
    }
}
