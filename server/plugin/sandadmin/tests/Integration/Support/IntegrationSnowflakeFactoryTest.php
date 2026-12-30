<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use PHPUnit\Framework\TestCase;

final class IntegrationSnowflakeFactoryTest extends TestCase
{
    public function testEnsureRuntimeRenewsBeforeWindowRunsOut(): void
    {
        $window = IntegrationSnowflakeFactory::remountRuntime()->window();
        // 走到时间窗只剩不足五秒、本地租约仍远未到期的位置。
        usleep(max(0, $window->endMs - (int) floor(microtime(true) * 1000) - 4_500) * 1000);

        $renewed = IntegrationSnowflakeFactory::ensureRuntime()->window();

        self::assertGreaterThanOrEqual(5_000, $renewed->endMs - (int) floor(microtime(true) * 1000));
    }
}
