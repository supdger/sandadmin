<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Schedule;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Schedule\MappedScheduleSource;
use Sandadmin\Schedule\PdoScheduleStore;
use Sandadmin\Schedule\RedisScheduleLock;
use Sandadmin\Schedule\MappedScheduleHandlerFactory;
use Sandadmin\Schedule\ScheduleConfig;
use Sandadmin\Schedule\ScheduleContext;
use Sandadmin\Schedule\ScheduleEngine;
use Sandadmin\Schedule\ScheduleHandler;
use Sandadmin\Schedule\ScheduleSpec;
use Sandadmin\Tests\Integration\Support\PgScheduleCase;
use Sandadmin\Tests\Support\FixedClock;

/**
 * 调度存储与执行引擎的真实双库验证；测试库须已应用基线迁移。
 */
#[Group('integration')]
final class PdoScheduleStoreTest extends PgScheduleCase
{
    public function testCronScheduleExecutesAfterShortClaimTransaction(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.tick', self::time($now));
        $store = self::scheduleStore(new MappedScheduleSource([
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
            self::redisLock(),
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
        $store = self::scheduleStore(new MappedScheduleSource([
            'host.abort' => ScheduleSpec::cron('* * * * *'),
        ]));

        $claim = $store->beginClaim('host.abort', $now, 300);
        self::assertNotNull($claim);
        self::assertGreaterThan(0, $claim->runId);
        $store->abortClaim($claim, $now);

        $run = self::query('SELECT error_code, finish_time FROM sand_system_schedule_run')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($run);
        self::assertSame('interrupted', $run['error_code']);
        self::assertNotNull($run['finish_time']);
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.abort'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-01 00:01', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));
    }

    public function testCronOverrideInScheduleJsonIsUsed(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.override', self::time($now), '{"freq":"cron","cron":"5 * * * *","misfire":"fire_once"}');
        $store = self::scheduleStore(new MappedScheduleSource([]));
        $handler = new class implements ScheduleHandler {
            public function handle(ScheduleContext $context): void
            {
            }
        };
        $engine = new ScheduleEngine(
            $store,
            new MappedScheduleHandlerFactory(['host.override' => $handler]),
            self::redisLock(),
            new FixedClock('2026-01-01 00:00:00'),
            new ScheduleConfig(),
            'integration-worker',
        );

        self::assertSame(1, $engine->tick());
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.override'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-01 00:05', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));
    }

    public function testFiredOnceScheduleBecomesTerminalAndLeavesPolling(): void
    {
        // 回归：完结的单次调度不得反复占据轮询批次（MySQL  NULLS FIRST 排序会饿死循环任务）。
        self::insertSchedule('host.once', '2026-01-01 00:00:00', '{"freq":"once","once_at":"2026-01-01T00:00:00Z","misfire":"fire_once"}');
        // 覆盖 update_time 为执行同一秒：MySQL 对无值变化的 UPDATE 可能返回 0，
        // 单次任务推进 next NULL 不能因此被误判失败。
        self::pdo()->exec("UPDATE sand_system_schedule SET update_time = '2026-01-01 00:00:10' WHERE code = 'host.once'");
        $store = self::scheduleStore(new MappedScheduleSource([]));
        $handler = new class implements ScheduleHandler {
            public int $count = 0;

            public function handle(ScheduleContext $context): void
            {
                $this->count++;
            }
        };
        $engine = new ScheduleEngine(
            $store,
            new MappedScheduleHandlerFactory(['host.once' => $handler]),
            self::redisLock(),
            new FixedClock('2026-01-01 00:00:10'),
            new ScheduleConfig(),
            'integration-worker',
        );

        self::assertSame(1, $engine->tick());
        self::assertSame(1, $handler->count);

        $row = self::query("SELECT next_run_time, last_run_time FROM sand_system_schedule WHERE code = 'host.once'")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertNull($row['next_run_time']);
        self::assertNotNull($row['last_run_time']);

        // 完结后第二轮轮询不再选中该行，也不再产生执行记录
        self::assertSame(0, $engine->tick());
        self::assertSame(1, $handler->count);
        $runs = self::query('SELECT COUNT(*) FROM sand_system_schedule_run')->fetchColumn();
        self::assertSame(1, (int) $runs);
    }

    public function testExpiredOnceInitializationWritesTerminalMarker(): void
    {
        // 从未初始化过一次性的过期任务：首轮不写执行记录，但必须落下完结标记，
        // 否则行被当作“未初始化”每秒空扫。
        self::insertSchedule('host.expired', null, '{"freq":"once","once_at":"2026-01-01T00:00:00Z","misfire":"skip"}');
        $store = self::scheduleStore(new MappedScheduleSource([]));
        $handler = new class implements ScheduleHandler {
            public function handle(ScheduleContext $context): void
            {
            }
        };
        $engine = new ScheduleEngine(
            $store,
            new MappedScheduleHandlerFactory(['host.expired' => $handler]),
            self::redisLock(),
            new FixedClock('2026-01-02 00:00:00'),
            new ScheduleConfig(),
            'integration-worker',
        );

        self::assertSame(0, $engine->tick());
        $row = self::query("SELECT next_run_time, last_run_time FROM sand_system_schedule WHERE code = 'host.expired'")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertNull($row['next_run_time']);
        self::assertNotNull($row['last_run_time']);
        self::assertSame(0, $engine->tick());
    }

    public function testBeginClaimCommitsBeforeHandlerAndCrashTakeoverRejectsLateWrite(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.takeover', self::time($now));
        $store = self::scheduleStore(new MappedScheduleSource([
            'host.takeover' => ScheduleSpec::cron('* * * * *'),
        ]));

        $first = $store->beginClaim('host.takeover', $now, 60);
        self::assertNotNull($first);
        self::assertFalse(self::pdo()->inTransaction(), '认领返回前短事务必须已经提交');
        self::assertSame('2026-01-01 00:00:00+00:00', $first->fireTime->format('Y-m-d H:i:sP'));
        $runCount = self::query('SELECT COUNT(*) FROM sand_system_schedule_run')->fetchColumn();
        self::assertSame(1, (int) $runCount);

        // 租约未过期时第二个 worker（独立数据库连接）不能接管；过期后接管同一触发实例并换新令牌。
        $secondPdo = self::freshConnection();
        self::assertInstanceOf(\PDO::class, $secondPdo);
        $secondStore = new PdoScheduleStore($secondPdo, new MappedScheduleSource([
            'host.takeover' => ScheduleSpec::cron('* * * * *'),
        ]));
        self::assertNull($secondStore->beginClaim('host.takeover', $now->modify('+30 seconds'), 60));
        $second = $secondStore->beginClaim('host.takeover', $now->modify('+61 seconds'), 60);
        self::assertNotNull($second);
        self::assertSame($first->runId, $second->runId);
        self::assertSame($first->fireTime->format('Y-m-d H:i:s'), $second->fireTime->format('Y-m-d H:i:s'));
        self::assertNotSame($first->claimToken, $second->claimToken);

        try {
            $store->finishRun($first, true, $now->modify('+62 seconds'), null, null);
            self::fail('旧调度令牌不得晚到回写');
        } catch (\Sandadmin\Schedule\InvalidScheduleException) {
        }
        $secondStore->finishRun($second, true, $now->modify('+62 seconds'), null, null);
        $succeeded = self::query('SELECT succeeded FROM sand_system_schedule_run')->fetchColumn();
        self::assertTrue(in_array($succeeded, [true, 1, '1', 't'], true));
    }



    public function testRenewClaimRefreshesDatabaseLeaseAndExpiredWriteIsRejected(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.renew', self::time($now));
        $store = self::scheduleStore(new MappedScheduleSource([
            'host.renew' => ScheduleSpec::cron('* * * * *'),
        ]));
        $claim = $store->beginClaim('host.renew', $now, 10);
        self::assertNotNull($claim);

        self::assertTrue($store->renewClaim($claim, $now->modify('+8 seconds'), 10));
        $leaseEnd = self::query('SELECT lease_expire_time FROM sand_system_schedule_run')->fetchColumn();
        self::assertIsString($leaseEnd);
        self::assertSame('2026-01-01 00:00:18', (new \DateTimeImmutable($leaseEnd, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'));

        self::assertFalse($store->renewClaim($claim, $now->modify('+19 seconds'), 10));
        try {
            $store->finishRun($claim, true, $now->modify('+19 seconds'), null, null);
            self::fail('过期调度租约不得回写');
        } catch (\Sandadmin\Schedule\InvalidScheduleException) {
        }
    }

    public function testExpiredUnfinishedDailyRunIsPolledBeforeNextOccurrence(): void
    {
        $fire = new \DateTimeImmutable('2026-01-01 03:20:00+00:00');
        self::insertSchedule('host.daily-recovery', self::time($fire), '{"freq":"cron","cron":"20 3 * * *","misfire":"fire_once"}');
        $store = self::scheduleStore(new MappedScheduleSource([]));

        $first = $store->beginClaim('host.daily-recovery', $fire, 60);
        self::assertNotNull($first);
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.daily-recovery'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-02 03:20', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));

        $recoverTime = $fire->modify('+61 seconds');
        $due = $store->dueEntries($recoverTime, 10);
        self::assertSame(['host.daily-recovery'], array_map(static fn ($entry): string => $entry->code, $due));
        $second = $store->beginClaim('host.daily-recovery', $recoverTime, 60);
        self::assertNotNull($second);
        self::assertSame($first->runId, $second->runId);
        self::assertSame($first->fireTime->format('Y-m-d H:i:s'), $second->fireTime->format('Y-m-d H:i:s'));
    }

    public function testFireOnceMisfireKeepsFirstInstanceButSkipsIntermediateOccurrences(): void
    {
        $due = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:03:30+00:00');
        self::insertSchedule('host.fire-once', self::time($due), '{"freq":"cron","cron":"* * * * *","misfire":"fire_once"}');
        $store = self::scheduleStore(new MappedScheduleSource([]));

        $claim = $store->beginClaim('host.fire-once', $now, 60);
        self::assertNotNull($claim);
        self::assertSame('2026-01-01 00:00:00', $claim->fireTime->format('Y-m-d H:i:s'));
        $store->finishRun($claim, true, $now->modify('+1 second'), null, null);

        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.fire-once'")->fetchColumn();
        self::assertIsString($next);
        self::assertSame('2026-01-01 00:04', (new \DateTimeImmutable($next, new \DateTimeZone('UTC')))->format('Y-m-d H:i'));
        self::assertNull($store->beginClaim('host.fire-once', $now->modify('+2 seconds'), 60));
        self::assertSame(1, (int) self::query('SELECT COUNT(*) FROM sand_system_schedule_run')->fetchColumn());
    }

    public function testFinishedFireInstanceIsNotExecutedAgain(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.idempotent', self::time($now));
        $store = self::scheduleStore(new MappedScheduleSource([
            'host.idempotent' => ScheduleSpec::cron('* * * * *'),
        ]));
        $claim = $store->beginClaim('host.idempotent', $now, 60);
        self::assertNotNull($claim);
        $store->finishRun($claim, true, $now->modify('+10 seconds'), null, null);

        // 管理员/异常恢复把 next_run_time 倒回同一触发点时，唯一实例约束让它只推进不重跑。
        self::pdo()->exec("UPDATE sand_system_schedule SET next_run_time = '" . self::time($now) . "' WHERE code = 'host.idempotent'");
        self::assertNull($store->beginClaim('host.idempotent', $now->modify('+20 seconds'), 60));
        $count = self::query('SELECT COUNT(*) FROM sand_system_schedule_run')->fetchColumn();
        self::assertSame(1, (int) $count);
    }

    public function testOnceScheduleCrashRecoveryWinsOverHistoricalTerminalMarker(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.once-recovery', self::time($now), '{"freq":"once","once_at":"2026-01-01T00:00:00Z","misfire":"fire_once"}');
        $dialect = \Sandadmin\Infra\Db\SqlDialect::fromPdo(self::pdo());
        $trigger = $dialect->identifier('trigger');
        $statement = self::pdo()->prepare(
            'INSERT INTO sand_system_schedule_run (schedule_code, ' . $trigger . ', start_time, fire_time, finish_time, succeeded)'
            . ' VALUES (:code, :trigger, :start_time, :fire_time, :finish_time, :succeeded)'
        );
        self::assertNotFalse($statement);
        $statement->execute([
            'code' => 'host.once-recovery',
            'trigger' => 'schedule',
            'start_time' => self::time($now->modify('-2 days')),
            'fire_time' => self::time($now->modify('-2 days')),
            'finish_time' => self::time($now->modify('-2 days +1 minute')),
            'succeeded' => true,
        ]);
        self::pdo()->exec("UPDATE sand_system_schedule SET last_run_time = '" . self::time($now->modify('-2 days +1 minute')) . "' WHERE code = 'host.once-recovery'");
        $store = self::scheduleStore(new MappedScheduleSource([]));

        $first = $store->beginClaim('host.once-recovery', $now, 1);
        self::assertNotNull($first);
        $next = self::query("SELECT next_run_time FROM sand_system_schedule WHERE code = 'host.once-recovery'")->fetchColumn();
        self::assertNull($next === false ? null : $next);

        $second = $store->beginClaim('host.once-recovery', $now->modify('+2 seconds'), 60);
        self::assertNotNull($second, '单次任务有历史完结记录时也必须接管当前未完成任务');
        self::assertSame($first->runId, $second->runId);
        self::assertNotSame($first->claimToken, $second->claimToken);
    }

    public function testDueEntriesLimitsInSqlAndSkipsSingleBrokenRow(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        self::insertSchedule('host.broken', self::time($now), '{"freq":"cron"}');
        for ($index = 0; $index < 8; $index++) {
            self::insertSchedule('host.valid-' . $index, self::time($now), '{"freq":"cron","cron":"* * * * *"}');
        }
        $store = self::scheduleStore(new MappedScheduleSource([]));

        $entries = $store->dueEntries($now, 5);

        self::assertCount(4, $entries);
        self::assertSame('host.valid-0', $entries[0]->code);
        foreach ($entries as $entry) {
            self::assertNotSame('host.broken', $entry->code);
        }
    }


    private static function redisLock(): RedisScheduleLock
    {
        $url = getenv('SAND_TEST_REDIS_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_REDIS_URL 指向真实 Redis');
        }
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        $path = parse_url($url, PHP_URL_PATH);
        $redis = new \Redis();
        if (!$redis->connect(is_string($host) && $host !== '' ? $host : '127.0.0.1', is_int($port) ? $port : 6379, 1.0)) {
            self::fail('无法连接 SAND_TEST_REDIS_URL 指向的真实 Redis');
        }
        $database = is_string($path) && trim($path, '/') !== '' ? (int) trim($path, '/') : 0;
        if ($database > 0) {
            $redis->select($database);
        }
        $prefix = 'test:schedule-lock:' . bin2hex(random_bytes(6)) . ':';

        return new RedisScheduleLock(
            static function (string $script, int $keys, string $key, string $token, string $ttlMs) use ($redis): mixed {
                return $redis->rawCommand('EVAL', $script, $keys, $key, $token, $ttlMs);
            },
            $prefix,
        );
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
