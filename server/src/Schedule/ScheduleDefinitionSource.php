<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 调度默认定义来源（编译期静态清单）；数据库 schedule 字段只表示管理员覆盖。 */
interface ScheduleDefinitionSource
{
    public function definitionFor(string $code): ?ScheduleSpec;
}
