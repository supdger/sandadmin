<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Support;

use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Schedule\PdoScheduleStore;
use Sandadmin\Schedule\ScheduleDefinitionSource;

abstract class PgScheduleCase extends PgTaskCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::pdo()->exec('DELETE FROM sand_system_schedule_run');
        self::pdo()->exec('DELETE FROM sand_system_schedule');
    }

    protected static function scheduleStore(ScheduleDefinitionSource $definitions): PdoScheduleStore
    {
        return new PdoScheduleStore(self::pdo(), $definitions);
    }

    protected static function insertSchedule(string $code, ?string $nextRunTime, ?string $scheduleJson = null): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        $sql = 'INSERT INTO sand_system_schedule (code, plugin_code, enabled, schedule, next_run_time)
                VALUES (:code, NULL, TRUE, '
                . ($scheduleJson === null ? 'NULL' : $dialect->jsonParameter(':schedule'))
                . ', :next_run_time)';
        $statement = self::pdo()->prepare($sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':code', $code);
        if ($scheduleJson !== null) {
            $statement->bindValue(':schedule', $scheduleJson);
        }
        $statement->bindValue(':next_run_time', $nextRunTime);
        $statement->execute();
    }

    protected static function time(\DateTimeImmutable $time): string
    {
        return SqlDialect::fromPdo(self::pdo())->formatTime($time);
    }
}
