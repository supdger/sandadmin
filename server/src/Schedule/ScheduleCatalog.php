<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/**
 * 宿主内置调度清单（代码即定义，库里不存处理目标）。
 * 当前为空是显式状态：没有宿主内置调度被启用；新增内置调度时
 * 必须在两个映射中同时登记，插件调度经同一接口形状注入。
 */
final class ScheduleCatalog
{
    /** @return array<string, ScheduleSpec> */
    public static function hostDefinitions(): array
    {
        return [];
    }

    /** @return array<string, ScheduleHandler> */
    public static function hostHandlers(): array
    {
        return [];
    }
}
