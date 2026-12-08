<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 一次短事务认领出的计划触发实例；handler 在数据库事务外执行。 */
final readonly class ScheduleClaimedRun
{
    public function __construct(
        public ScheduleEntry $entry,
        public string $claimToken,
        public int $runId,
        public \DateTimeImmutable $fireTime,
    ) {
        if ($this->claimToken === '') {
            throw new InvalidScheduleException('调度认领令牌不能为空');
        }
        if ($this->runId < 1) {
            throw new InvalidScheduleException('调度执行记录编号不正确');
        }
    }
}
