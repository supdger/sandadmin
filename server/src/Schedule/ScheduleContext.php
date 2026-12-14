<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 单次调度执行的显式上下文；处理器不得把它塞进静态或进程缓存。 */
final readonly class ScheduleContext
{
    public function __construct(
        public string $code,
        public \DateTimeImmutable $fireTime,
        public int $runId,
    ) {
    }
}
