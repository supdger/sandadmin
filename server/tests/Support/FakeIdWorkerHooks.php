<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdWorkerHooks;

/** 启动装配测试钩子：只计数，不执行真实定时器或 shutdown 登记。 */
final class FakeIdWorkerHooks implements IdWorkerHooks
{
    public int $timers = 0;

    public int $shutdowns = 0;

    /** @var list<string> */
    public array $alarms = [];

    public function alarm(string $message): void
    {
        $this->alarms[] = $message;
    }

    public function addTimer(float $seconds, callable $tick): int
    {
        $this->timers++;

        return $this->timers;
    }

    public function addShutdown(callable $callback): void
    {
        $this->shutdowns++;
    }
}
