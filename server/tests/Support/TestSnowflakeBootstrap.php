<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\SnowflakeRuntime;
use Webman\Bootstrap;
use Workerman\Worker;

/**
 * 真实 HTTP 测试的 worker 内发号装配。Webman worker fork 后各自执行，
 * 避免共享测试进程里的发号器进程归属；生产包不携带 tests 目录。
 */
final class TestSnowflakeBootstrap implements Bootstrap
{
    public static function start(?Worker $worker): void
    {
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
    }
}
