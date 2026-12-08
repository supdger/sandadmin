<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 显式编码 → 调度定义映射；不扫描目录、不做运行期反射注册。 */
final readonly class MappedScheduleDefinitionSource implements ScheduleDefinitionSource
{
    /** @param array<string, ScheduleSpec> $definitions */
    public function __construct(private array $definitions)
    {
    }

    public function definitionFor(string $code): ?ScheduleSpec
    {
        return $this->definitions[$code] ?? null;
    }
}
