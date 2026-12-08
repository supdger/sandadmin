<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

/** Workerman 定时器可直接驱动的配置热刷新契约。 */
interface ConfigRefresh
{
    /** 定时器间隔秒数，必须为正数。 */
    public function intervalSeconds(): int;

    /** 版本号变化时重建进程内配置副本；有变化返回 true。 */
    public function refresh(): bool;

    /** 清空进程内配置副本，供常驻进程回收与故障恢复使用。 */
    public function clearMemory(): void;
}
