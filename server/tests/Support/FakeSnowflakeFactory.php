<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\LeaseWindow;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeGenerator;

/** 测试发号器工厂：每次创建独立许可实例，禁止复用已经熔断或停止的租约对象。 */
final class FakeSnowflakeFactory
{
    private function __construct()
    {
    }

    public static function create(): LeasedSnowflake
    {
        $wallMs = (int) floor(microtime(true) * 1000);
        $monoMs = intdiv(hrtime(true), 1_000_000);
        $lifetimeMs = 3_600_000;
        $endMs = $wallMs + $lifetimeMs;
        $window = new LeaseWindow(
            1023,
            str_repeat('a', 32),
            random_bytes(32),
            1,
            $wallMs - 1000,
            $endMs,
            $endMs + 5000,
            $monoMs + $lifetimeMs + 5000 - SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS,
            'test-session',
            IdTestFactory::target(),
            $wallMs,
            $monoMs,
        );

        return new LeasedSnowflake(
            new SnowflakeGenerator(1023),
            $window,
            new FakeNodeCommand(),
            10,
            getmypid() ?: 1,
        );
    }
}
