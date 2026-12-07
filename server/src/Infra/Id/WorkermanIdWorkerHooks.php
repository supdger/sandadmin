<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Workerman\Timer;

/** 生产 worker 钩子：告警写 STDERR，定时器走 Workerman，退出回调走 PHP shutdown。 */
final class WorkermanIdWorkerHooks implements IdWorkerHooks
{
    public function alarm(string $message): void
    {
        fwrite(STDERR, '[sandadmin] ' . $message . PHP_EOL);
    }

    public function addTimer(float $seconds, callable $tick): int
    {
        return Timer::add($seconds, $tick);
    }

    public function addShutdown(callable $callback): void
    {
        register_shutdown_function($callback);
    }
}
