<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Schedule;

use PHPUnit\Framework\TestCase;
use Sandadmin\Schedule\CronExpression;
use Sandadmin\Schedule\InvalidScheduleException;

final class CronExpressionTest extends TestCase
{
    public function testNextTimeIsStrictlyAfterReferenceMinute(): void
    {
        $cron = CronExpression::parse('5 4 * * *');

        self::assertSame(
            '2026-01-02 04:05:00',
            $cron->nextAfter(new \DateTimeImmutable('2026-01-01 04:05:00', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')
        );
    }

    public function testStepAndHourRange(): void
    {
        $cron = CronExpression::parse('*/15 2-4 * * *');

        self::assertSame(
            '2026-01-01 02:15:00',
            $cron->nextAfter(new \DateTimeImmutable('2026-01-01 02:00:00+00:00'))->format('Y-m-d H:i:s')
        );
    }

    public function testNamesAndWeekdayAndBoundary(): void
    {
        $cron = CronExpression::parse('0 9 * JAN MON');

        self::assertSame(
            '2026-01-05 09:00:00',
            $cron->nextAfter(new \DateTimeImmutable('2026-01-01 10:00:00+00:00'))->format('Y-m-d H:i:s')
        );
    }

    public function testMonthDayAndWeekDayUseStandardOrRule(): void
    {
        $cron = CronExpression::parse('0 0 1 * MON');

        self::assertSame(
            '2026-01-05 00:00:00',
            $cron->nextAfter(new \DateTimeImmutable('2026-01-02 00:00:00+00:00'))->format('Y-m-d H:i:s')
        );
    }

    public function testLeapDay(): void
    {
        $cron = CronExpression::parse('0 0 29 2 *');

        self::assertSame(
            '2028-02-29 00:00:00',
            $cron->nextAfter(new \DateTimeImmutable('2027-01-01 00:00:00+00:00'))->format('Y-m-d H:i:s')
        );
    }

    public function testSundaySevenIsSunday(): void
    {
        $cron = CronExpression::parse('0 0 * * 7');

        self::assertSame(
            '2026-01-04 00:00:00',
            $cron->nextAfter(new \DateTimeImmutable('2026-01-01 00:00:00+00:00'))->format('Y-m-d H:i:s')
        );
    }

    public function testRejectsWrongFieldCount(): void
    {
        $this->expectException(InvalidScheduleException::class);
        CronExpression::parse('* * * *');
    }

    public function testRejectsOutOfRangeMinute(): void
    {
        $this->expectException(InvalidScheduleException::class);
        CronExpression::parse('60 * * * *');
    }

    public function testRejectsBadStep(): void
    {
        $this->expectException(InvalidScheduleException::class);
        CronExpression::parse('*/0 * * * *');
    }
}
