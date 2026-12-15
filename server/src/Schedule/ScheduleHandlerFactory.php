<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

interface ScheduleHandlerFactory
{
    /** @throws UnknownScheduleException 调度编码没有登记处理器 */
    public function forCode(string $code): ScheduleHandler;
}
