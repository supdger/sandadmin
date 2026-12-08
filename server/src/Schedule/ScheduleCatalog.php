<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/**
 * 宿主内置调度清单（代码即定义，库里不存处理目标）。
 * 定义与处理器必须在两个映射中用同一个 code 成对登记；插件调度的
 * 处理实例将来经统一扩展位注册合并，不按清单里的类名字符串动态实例化。
 */
final class ScheduleCatalog
{
    /** @return array<string, ScheduleSpec> */
    public static function hostDefinitions(): array
    {
        return [
            'host.log-cleanup' => ScheduleSpec::cron('10 3 * * *'),
            'host.message-cleanup' => ScheduleSpec::cron('20 3 * * *'),
        ];
    }

    /** @return array<string, ScheduleHandler> */
    public static function hostHandlers(): array
    {
        return [
            'host.log-cleanup' => new HostLogCleanupHandler(),
            'host.message-cleanup' => new HostMessageCleanupHandler(),
        ];
    }
}
