<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 一次 tick 对单个调度的执行决策。fireTimes 为空表示本轮只推进时间。 */
final readonly class SchedulePlan
{
    /**
     * @param list<\DateTimeImmutable> $fireTimes
     */
    public function __construct(
        public array $fireTimes,
        public ?\DateTimeImmutable $nextRunTime,
    ) {
    }
}
