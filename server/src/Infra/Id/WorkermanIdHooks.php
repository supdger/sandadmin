<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Workerman\Timer;

/** 生产 worker 钩子：告警优先写 STDERR，daemon 关闭后落 Workerman 日志。 */
final class WorkermanIdHooks implements IdWorkerHooks
{
    public function alarm(string $message): void
    {
        $line = '[sandadmin] ' . $message;
        if (is_resource(STDERR)) {
            fwrite(STDERR, $line . PHP_EOL);
            return;
        }
        if (class_exists(\Workerman\Worker::class)) {
            \Workerman\Worker::log($line);
        }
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
