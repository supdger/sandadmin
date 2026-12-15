<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

interface ScheduleLease
{
    /** 续租必须按持锁令牌校验；已过期/已释放或令牌不符时返回 false。 */
    public function renew(int $ttlSeconds): bool;

    /** 释放必须按持锁令牌校验；已过期/已释放时静默成功。 */
    public function release(): void;
}
