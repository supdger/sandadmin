<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

final class GracefulDrainAcceptanceTest extends TestCase
{
    public function testAcceptanceKeepsDedicatedPortRangeAndPreciseProcessControl(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/tools/accept-graceful-drain.php');
        self::assertIsString($source);
        self::assertStringContainsString('const GD_PORT_MIN = 19100;', $source);
        self::assertStringContainsString('const GD_PORT_MAX = 19199;', $source);
        self::assertStringContainsString('--lb-wait-seconds=1', $source);
        self::assertStringContainsString('/tools/release-sequence.php', $source);
        self::assertStringContainsString('proc_terminate($process)', $source);
        self::assertStringNotContainsString('shell_exec(', $source);
        self::assertStringNotContainsString('pkill ', $source);
        self::assertStringNotContainsString('killall ', $source);
    }

    public function testAcceptanceRequiresDevSseAndLocalEnvironmentIsolation(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/tools/accept-graceful-drain.php');
        self::assertIsString($source);
        self::assertStringContainsString('/api/dev/stream/ping', $source);
        self::assertStringContainsString('/api/dev/stream/sse', $source);
        self::assertStringContainsString('SANDADMIN_WEB_WORKERS', $source);
        self::assertStringContainsString('SANDADMIN_RELEASE_DRAIN_FILE', $source);
        self::assertStringContainsString('server/.env 存在；本验收拒绝读取本地环境', $source);
    }

    public function testAcceptanceIsRegisteredAsDevelopmentOnly(): void
    {
        $manifest = file_get_contents(dirname(__DIR__, 4) . '/tools/dev-only-paths.txt');
        self::assertIsString($manifest);
        self::assertStringContainsString('rm tools/accept-graceful-drain.php', $manifest);
    }
}
