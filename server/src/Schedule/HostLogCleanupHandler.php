<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Sandadmin\Infra\Log\LogFileCleaner;
use Sandadmin\Infra\Log\LogRetentionPolicy;

/** 宿主日志清理调度：按 log 配置里各通道的留存天数删除滚动日志。 */
final class HostLogCleanupHandler implements ScheduleHandler
{
    public function handle(ScheduleContext $context): void
    {
        $config = function_exists('config') ? config('log', []) : [];
        if (!is_array($config)) {
            throw new InvalidScheduleException('日志配置不正确');
        }
        $policy = LogRetentionPolicy::fromArray($config);
        (new LogFileCleaner())->clean($policy, $context->fireTime);
    }
}
