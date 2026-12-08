<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** worker 生命周期钩子端口：告警、续租定时器与正常退出回调各只有静态方法入口。 */
interface IdWorkerHooks
{
    public function alarm(string $message): void;

    /** @param callable(): void $tick */
    public function addTimer(float $seconds, callable $tick): int;

    /** @param callable(): void $callback */
    public function addShutdown(callable $callback): void;
}
