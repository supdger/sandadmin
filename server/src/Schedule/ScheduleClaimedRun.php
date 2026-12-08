<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 数据库行锁保护中的一条调度；只在 ScheduleStore 事务内有效。 */
final readonly class ScheduleClaimedRun
{
    public function __construct(
        public ScheduleEntry $entry,
        public string $claimToken,
    ) {
        if ($this->claimToken === '') {
            throw new InvalidScheduleException('调度认领令牌不能为空');
        }
    }
}
