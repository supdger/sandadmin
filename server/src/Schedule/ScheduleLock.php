<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/** 分布式调度锁契约；实现必须跨进程/跨机器互斥。 */
interface ScheduleLock
{
    public function acquire(string $key, int $ttlSeconds, string $owner): ?ScheduleLease;
}
