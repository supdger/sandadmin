<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 显式编码 → 处理器映射；不从字符串动态实例化类。 */
final readonly class MappedScheduleHandlerFactory implements ScheduleHandlerFactory
{
    /** @param array<string, ScheduleHandler> $handlers */
    public function __construct(private array $handlers)
    {
    }

    public function forCode(string $code): ScheduleHandler
    {
        $handler = $this->handlers[$code] ?? null;
        if (!$handler instanceof ScheduleHandler) {
            throw new UnknownScheduleException('调度处理器未登记: ' . $code);
        }

        return $handler;
    }
}
