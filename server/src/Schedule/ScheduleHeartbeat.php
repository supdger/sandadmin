<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Sandadmin\Task\Clock;

/**
 * 单次调度执行的数据库租约心跳。长耗时处理器必须在循环或阶段边界调用
 * ScheduleContext::heartbeat()；PHP 同步处理器不能被引擎安全地并发续租。
 */
final class ScheduleHeartbeat
{
    public function __construct(
        private readonly ScheduleStore $store,
        private readonly ScheduleClaimedRun $claim,
        private readonly ScheduleLease $lease,
        private readonly Clock $clock,
        private readonly int $leaseSeconds,
    ) {
    }

    public function renew(): void
    {
        if ($this->leaseSeconds < 1) {
            throw new InvalidScheduleException('调度认领租约必须是正整数秒');
        }
        $now = $this->clock->now();
        if (!$this->store->renewClaim($this->claim, $now, $this->leaseSeconds)) {
            throw new InvalidScheduleException('调度租约续租失败，认领已失效');
        }
        // Redis 锁只是第一道防重入，数据库租约才是最终兜底；锁续租失败不能否决已续上的数据库租约。
        $this->lease->renew($this->leaseSeconds);
    }
}
