<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Schedule;

use PHPUnit\Framework\TestCase;
use Sandadmin\Schedule\MisfirePolicy;
use Sandadmin\Schedule\SchedulePlanner;
use Sandadmin\Schedule\ScheduleSpec;

final class SchedulePlannerTest extends TestCase
{
    public function testSkipMisfireDoesNotExecute(): void
    {
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::Skip);
        $expected = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:03:00+00:00');

        $plan = SchedulePlanner::plan($spec, $expected, $now, 10);

        self::assertSame([], $plan->fireTimes);
        self::assertSame('2026-01-01 00:04:00', $plan->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testFireOnceMisfireExecutesOnlyOnce(): void
    {
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::FireOnce);
        $expected = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:03:00+00:00');

        $plan = SchedulePlanner::plan($spec, $expected, $now, 10);

        self::assertCount(1, $plan->fireTimes);
        self::assertSame('2026-01-01 00:00:00', $plan->fireTimes[0]->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-01 00:04:00', $plan->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testRunAllIsBoundedAndKeepsBacklog(): void
    {
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::RunAll);
        $expected = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:05:00+00:00');

        $plan = SchedulePlanner::plan($spec, $expected, $now, 3);

        self::assertCount(3, $plan->fireTimes);
        self::assertSame('2026-01-01 00:03:00', $plan->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testOnceRunsThenEnds(): void
    {
        $spec = ScheduleSpec::once(new \DateTimeImmutable('2026-01-01 00:00:00+00:00'));
        $plan = SchedulePlanner::plan(
            $spec,
            new \DateTimeImmutable('2026-01-01 00:00:00+00:00'),
            new \DateTimeImmutable('2026-01-01 00:00:00+00:00'),
            10,
        );

        self::assertCount(1, $plan->fireTimes);
        self::assertNull($plan->nextRunTime);
    }

    public function testSkipPolicyStillFiresOnTimePollWithFractionalSeconds(): void
    {
        // 回归：SystemClock 带小数秒，准点轮询比整分触发点晚零点几秒，
        // skip 策略不得把它误当漏触发丢弃。
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::Skip);
        $expected = new \DateTimeImmutable('2026-01-01 00:03:00.000000+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:03:00.412345+00:00');

        $plan = SchedulePlanner::plan($spec, $expected, $now, 10);

        self::assertCount(1, $plan->fireTimes);
        self::assertSame('2026-01-01 00:03:00', $plan->fireTimes[0]->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-01 00:04:00', $plan->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testSkipPolicyDropsStrictlyMissedOccurrence(): void
    {
        $spec = ScheduleSpec::cron('* * * * *', MisfirePolicy::Skip);
        $expected = new \DateTimeImmutable('2026-01-01 00:02:00.000000+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:03:00.412345+00:00');

        $plan = SchedulePlanner::plan($spec, $expected, $now, 10);

        self::assertSame([], $plan->fireTimes);
    }

    public function testFractionalOnceFiresOnlyOnce(): void
    {
        // 回归：once_at 带小数秒时触发时间写库截回整秒，单次任务不得在同一分钟反复执行。
        $spec = ScheduleSpec::once(new \DateTimeImmutable('2026-01-01 00:00:30.500000+00:00'));
        $expected = new \DateTimeImmutable('2026-01-01 00:00:30.000000+00:00');
        $now = new \DateTimeImmutable('2026-01-01 00:00:30.700000+00:00');

        $plan = SchedulePlanner::plan($spec, $expected, $now, 10);

        self::assertCount(1, $plan->fireTimes);
        self::assertNull($plan->nextRunTime);
    }

    public function testFutureOnceInitializesWithoutFiring(): void
    {
        $spec = ScheduleSpec::once(new \DateTimeImmutable('2026-01-01 00:05:00+00:00'));
        $plan = SchedulePlanner::plan($spec, null, new \DateTimeImmutable('2026-01-01 00:00:00+00:00'), 10);

        self::assertSame([], $plan->fireTimes);
        self::assertSame('2026-01-01 00:05:00', $plan->nextRunTime?->format('Y-m-d H:i:s'));
    }

    public function testOnceInitializationInsideTruncationWindowStillFires(): void
    {
        // 回归：首轮轮询落在整秒截断窗口内（触发秒的零头部分）时，
        // 单次任务必须照常执行，不得被当作过期写终态。
        $spec = ScheduleSpec::once(new \DateTimeImmutable('2026-01-01 00:00:30.500000+00:00'));
        $plan = SchedulePlanner::plan($spec, null, new \DateTimeImmutable('2026-01-01 00:00:30.200000+00:00'), 10);

        self::assertCount(1, $plan->fireTimes);
        self::assertNull($plan->nextRunTime);
    }

    public function testExpiredOnceInitializationFollowsMisfirePolicy(): void
    {
        $spec = ScheduleSpec::once(new \DateTimeImmutable('2026-01-01 00:00:00+00:00'), MisfirePolicy::FireOnce);
        $plan = SchedulePlanner::plan($spec, null, new \DateTimeImmutable('2026-01-02 00:00:00+00:00'), 10);

        self::assertCount(1, $plan->fireTimes);
        self::assertNull($plan->nextRunTime);
    }
}
