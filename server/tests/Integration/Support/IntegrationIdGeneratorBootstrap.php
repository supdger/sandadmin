<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Sandadmin\Infra\Id\SnowflakeRuntime;
use Webman\Bootstrap;

/**
 * 集成 HTTP 进程的发号器装配：显式测试开关打开时，每个 worker 用真实登记库
 * 与文件持久化见证领取租约；生产配置不引用本类，缺少租约仍按原门禁拒启。
 */
final class IntegrationIdGeneratorBootstrap implements Bootstrap
{
    public static function start(mixed $worker): void
    {
        if (getenv('SAND_TEST_INTEGRATION_IDGEN') !== '1' || SnowflakeRuntime::hasGenerator()) {
            return;
        }
        IntegrationSnowflakeFactory::remountRuntime();
    }
}
