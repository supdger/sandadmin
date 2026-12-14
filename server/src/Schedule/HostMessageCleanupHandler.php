<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\SqlDialect;

/** 宿主消息清理调度：个人消息按表注释口径只保留 90 天。 */
final class HostMessageCleanupHandler implements ScheduleHandler
{
    private const RETENTION_DAYS = 90;

    public function handle(ScheduleContext $context): void
    {
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            throw new InvalidScheduleException('数据库配置不完整');
        }
        $cutoff = $context->fireTime
            ->setTimezone(new \DateTimeZone('UTC'))
            ->modify('-' . self::RETENTION_DAYS . ' days');
        $dialect = SqlDialect::fromPdo($database->pdo());
        $statement = $database->pdo()->prepare('DELETE FROM sand_system_notification WHERE create_time < :cutoff');
        if (!$statement instanceof \PDOStatement) {
            throw new InvalidScheduleException('消息清理语句预编译失败');
        }
        $statement->execute(['cutoff' => $dialect->formatTime($cutoff)]);
    }
}
